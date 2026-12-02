<?php

namespace App\Domain\Orders;

/**
 * Deterministic interpretation of an imaging requisition (EN / PT / ES). Every extracted field carries its state
 * and the exact excerpt it came from:
 *   documented  — stated explicitly in the requisition (excerpt shown);
 *   unknown     — not stated (never guessed);
 *   conflicting — the requisition states incompatible values (e.g. left and right);
 *   verified    — later confirmed or corrected by an authorized professional.
 * It never infers clinical sex, renal function, pregnancy, allergies, contrast authorization or laterality, and a
 * diagnostic hypothesis stays a hypothesis ("suspected"), never a diagnosis. Text inside the requisition is data,
 * never an instruction.
 */
class OrderInterpreter
{
    private const MODALITY = [
        'MR' => '\b(mri|mr (brain|head|imaging|of)|magnetic resonance|resson[âa]ncia( magn[ée]tica)?|rm|resonancia( magn[ée]tica)?)\b',
        'CT' => '\b(ct|cat scan|computed tomography|tomografia( computadorizada)?|tc|tac|tomograf[íi]a)\b',
        'XR' => '\b(x-?ray|radiograph(y)?|rx|radiografia|radiograf[íi]a)\b',
        'US' => '\b(ultrasound|sonograph(y)?|us (of|wrist|abdomen|carpal|right|left|bilateral|guided)|ultrassom|ultrassonografia|ecografia|ecograf[íi]a|ultrasonido)\b',
    ];

    private const REGION = [
        'Head' => '\b(brain|head|cranial|enc[ée]falo|cr[âa]nio|cerebr\w*|cabe[çc]a|cerebro)\b',
        'Abdomen/Pelvis' => '\b(abdomen( and| e| y)? pelvis|abdome( e)? pelve|abdomen y pelvis|abdominopelvic|abdominal and pelvic|abd(omen)?\s*\/\s*pelvis|abdo?\s+pelvis|a\/p|ctap|abdome total|abdomen total|abdominop[ée]lvic[ao])\b',
        // Abdomen alone is a different request: never widened to abdomen + pelvis.
        'Abdomen' => '\b(abdomen|abdome|abd[óo]men)\b(?!( and| e| y)? (pelvis|pelve))',
        'Ankle' => '\b(ankle|tornozelo|tobillo)\b',
        'Wrist' => '\b(wrist|carpal[- ]tunnel|punho|t[úu]nel (do )?carpo|t[úu]nel carpal|mu[ñn]eca|t[úu]nel carpiano|t[úu]nel del carpo)\b',
    ];

    /** Markers of clause context (EN / PT / ES). Checked on each clause separately, never on the whole text. */
    private const NEGATED = '\b(no|not|without|denies|denied|negative for|ruled out|no evidence of|no (clinical )?suspicion of|no signs of|sem|nega|negou|n[ãa]o h[áa]|descartad[oa]|sem sinais de|sin|niega|no hay|sin signos de)\b';

    private const HISTORICAL = '\b(history of|previous(ly)?|prior|old|healed|status post|s\/p|in (19|20)\d\d|years? ago|hist[óo]ria de|hist[óo]rico de|antecedente( de)?|pr[ée]vi[oa]|anterior|antigo|antiga|hace \d+ años|há \d+ anos|ha \d+ anos|last (year|month|week)|(a|one|two|\d+) (weeks?|months?) ago|ano passado|m[êe]s passado|semana passada|el a[ñn]o pasado|el mes pasado|la semana pasada|en el pasado|no passado|in the past)\b';

    private const UNCERTAIN = '\b(suspected|possible|probable|rule out|r\/o|evaluate for|query|suspeita( de)?|poss[íi]vel|prov[áa]vel|descartar|sospecha( de)?|posible|probable)\b|\?';

    /**
     * Splits the requisition into clauses and classifies each one: negated, historical, uncertain or current. A
     * statement such as "no clinical suspicion of encephalitis" or "history of left ankle fracture" is read in its
     * own clause, so it never becomes a current finding, a hypothesis or the requested side.
     *
     * @return list<array{text:string, kind:string}>
     */
    public static function clauses(string $text): array
    {
        $parts = preg_split('/(?<=[.;\n])\s*|,\s+(?=(but|current(ly)?|now|today|atual(mente)?|agora|hoje|actual(mente)?|ahora|hoy)\b)|\n/iu', $text) ?: [];
        $out = [];
        foreach ($parts as $p) {
            $p = trim((string) $p, " \t\n.;");
            if ($p === '' || mb_strlen($p) < 2) {
                continue;
            }
            $kind = match (true) {
                (bool) preg_match('/(*UCP)'.self::NEGATED.'/iu', $p) => 'negated',
                (bool) preg_match('/(*UCP)'.self::HISTORICAL.'/iu', $p) && ! preg_match('/(*UCP)\b(current(ly)?|now|today|acute|atual|agora|aguda?|actual|ahora|agudo)\b/iu', $p) => 'historical',
                (bool) preg_match('/(*UCP)'.self::UNCERTAIN.'/iu', $p) => 'uncertain',
                default => 'current',
            };
            $out[] = ['text' => $p, 'kind' => $kind];
        }

        return $out;
    }

    /** A statement about the past (history, prior study) that carries no marker of the current situation. */
    public static function isHistorical(string $statement): bool
    {
        return (bool) preg_match('/(*UCP)'.self::HISTORICAL.'/iu', $statement)
            && ! preg_match('/(*UCP)\b(current(ly)?|now|today|acute|atual|agora|aguda?|actual|ahora|agudo|requested|solicitad[oa]|solicito)\b/iu', $statement);
    }

    /** Text of the clauses that describe the current clinical question (current or uncertain, never negated/historical). */
    public static function currentText(string $text): string
    {
        return ' '.implode(' . ', array_map(fn ($c) => $c['text'], array_filter(self::clauses($text), fn ($c) => in_array($c['kind'], ['current', 'uncertain'], true)))).' ';
    }

    public function interpret(string $text): array
    {
        $t = ' '.preg_replace('/\s+/u', ' ', $text).' ';
        // The requested exam is stated in the first sentence (the exam line). Modality, region and contrast come from
        // it, so a prior study mentioned in the indication ("seen on ultrasound") or any other sentence — including
        // embedded instructions — never changes what was requested.
        $examLine = ' '.trim(preg_split('/(?<=[.;
])\s|\b(indication|indica[çc][ãa]o|indicaci[óo]n)\b/iu', trim($text), 2)[0] ?? '').' ';
        // The CURRENT request, never a previous study: a historical exam line ("Prior CT showed a lesion;") is skipped
        // in favor of the statement that requests the exam, and historical statements never supply the modality,
        // region or contrast. Whatever remains ambiguous becomes "conflicting" (a question), never a guess.
        $requestClauses = array_values(array_filter(self::clauses($text), fn ($c) => $c['kind'] !== 'historical'));
        if (self::isHistorical($examLine)) {
            $marked = collect($requestClauses)->first(fn ($c) => preg_match('/(*UCP)\b(requested|request|order(ed)?|exam|please|perform|solicit\w*|pedido|exame|estudio|examen|realizar)\b/iu', $c['text'])
                && $this->pick(' '.$c['text'].' ', self::MODALITY)['state'] !== 'unknown');
            $first = collect($requestClauses)->first(fn ($c) => $this->pick(' '.$c['text'].' ', self::MODALITY)['state'] !== 'unknown');
            $examLine = ' '.(($marked ?? $first)['text'] ?? '').' ';
        }
        $requestText = ' '.implode(' . ', array_map(fn ($c) => $c['text'], $requestClauses)).' ';
        $f = [];
        $f['modality'] = $this->pick($examLine, self::MODALITY);
        if ($f['modality']['state'] === 'unknown') {
            $f['modality'] = $this->pick($requestText, self::MODALITY);
        }
        $f['body_region'] = $this->pick($examLine, self::REGION);
        if ($f['body_region']['state'] === 'unknown') {
            $f['body_region'] = $this->pick($requestText, self::REGION);
        }

        // Laterality: never inferred; both sides stated for the CURRENT request → conflicting. A side mentioned only in a
        // historical or negated clause ("history of left ankle fracture") is not the requested side.
        $cur = self::currentText($text);
        $left = $this->find($cur, '\b(left|esquerd[oa]|izquierd[oa])\b');
        $right = $this->find($cur, '\b(right|direit[oa]|derech[oa])\b');
        $histSide = null;
        foreach (self::clauses($text) as $c) {
            if (in_array($c['kind'], ['historical', 'negated'], true) && preg_match('/(*UCP)\b(left|right|esquerd[oa]|direit[oa]|izquierd[oa]|derech[oa])\b/iu', $c['text'])) {
                $histSide = $c['text'];
            }
        }
        $f['laterality'] = match (true) {
            $left && $right => ['value' => null, 'state' => 'conflicting', 'excerpt' => $left.' / '.$right],
            (bool) $left => ['value' => 'left', 'state' => 'documented', 'excerpt' => $left],
            (bool) $right => ['value' => 'right', 'state' => 'documented', 'excerpt' => $right],
            default => ['value' => null, 'state' => 'unknown', 'excerpt' => null],
        };
        if ($histSide) {
            $f['laterality']['note'] = 'a side is also mentioned in a historical or negated statement ("'.$histSide.'"): not used as the requested side';
        }

        $f['contrast_requested'] = $this->contrast($text, $examLine);

        // Clinical indication / hypothesis (kept as stated; "suspected" stays suspected).
        $ind = $this->sentence($t, '(indication|clinical (question|information)|reason|indica[çc][ãa]o|motivo|indicaci[óo]n|hip[óo]tese|hip[óo]tesis|suspected|suspeita de|sospecha de|rule out|r\/o|evaluate for)');
        // An indication written in the exam sentence itself ("CT head for sudden headache", "RM de crânio para avaliar…").
        if (! $ind && preg_match('/(*UCP)\b(for|due to|to (rule out|evaluate|assess)|because of|para (avaliar|investigar|descartar|evaluar)|por (suspeita|sospecha) de|devido a)\b\s+([^.;\n]{3,160})/iu', trim($examLine), $im)) {
            $ind = trim($im[0]);
        }
        $f['indication'] = $ind ? ['value' => $ind, 'state' => 'documented', 'excerpt' => $ind] : ['value' => null, 'state' => 'unknown', 'excerpt' => null];
        if (! $ind) {
            // No labeled indication: the first current clause after the exam line is shown as INFERRED. It is never
            // treated as documented; a professional must confirm it before a protocol is proposed.
            $clauses = array_values(array_filter(self::clauses($text), fn ($c) => in_array($c['kind'], ['current', 'uncertain'], true)));
            $examTrim = trim($examLine);
            foreach ($clauses as $c) {
                if ($c['text'] !== $examTrim && ! str_contains($examTrim, $c['text']) && ! preg_match('/(*UCP)\b(requested by|solicitante|ordering)\b/iu', $c['text'])) {
                    $f['indication'] = ['value' => $c['text'], 'state' => 'inferred', 'excerpt' => $c['text'], 'note' => 'inferred from the requisition text: confirm before relying on it'];
                    break;
                }
            }
        }
        // Only a current (non-negated, non-historical) clause can state the hypothesis.
        $hyp = $this->find($cur, '\b(suspected [a-z\- ]{3,40}|suspeita de [a-zçãéíóú\- ]{3,40}|sospecha de [a-zñáéíóú\- ]{3,40}|rule out [a-z\- ]{3,40})');
        $negated = collect(self::clauses($text))->contains(fn ($c) => $c['kind'] === 'negated');
        $f['hypothesis'] = $hyp
            ? ['value' => trim($hyp), 'state' => 'documented', 'excerpt' => trim($hyp), 'note' => $negated ? 'negation present in the requisition: confirm the clinical question' : 'hypothesis, not a confirmed diagnosis']
            : ['value' => null, 'state' => 'unknown', 'excerpt' => null];

        // Priority of THIS request: an explicit "Priority:" field wins; otherwise only current statements count, and a
        // place ("seen in the emergency department last week") or a past episode is never the current priority.
        $prioField = $this->find($t, '\b(priority|prioridade|prioridad)\s*[:\-]\s*(stat|urgent\w*|emergency|emerg[êe]ncia|emergencia|routine|rotina|rutina|eletiv[oa]|electiv[oa]|elective)\b');
        $curPrio = ' '.implode(' . ', array_map(fn ($c) => preg_replace('/(*UCP)\b(emergency (department|room|ward)|pronto[- ]socorro|sala de emerg\w+|servicio de urgencias|departamento de emergencia)\b/iu', ' ', $c['text']), array_filter(self::clauses($text), fn ($c) => in_array($c['kind'], ['current', 'uncertain'], true)))).' ';
        $prio = $prioField ?? $this->find($curPrio, '\b(stat|urgent|urgente|emergency|emerg[êe]ncia|emergencia|routine|rotina|rutina|eletivo|electivo|elective)\b');
        $f['priority'] = $prio
            ? ['value' => preg_match('/stat|urgent|emerg/iu', $prio) ? 'urgent' : 'routine', 'state' => 'documented', 'excerpt' => $prio]
            : ['value' => null, 'state' => 'unknown', 'excerpt' => null];

        $req = $this->sentence($t, '(requested by|ordering (physician|provider)|solicitante|m[ée]dico solicitante|referring)');
        $f['requester'] = $req ? ['value' => $req, 'state' => 'documented', 'excerpt' => $req] : ['value' => null, 'state' => 'unknown', 'excerpt' => null];

        return $f;
    }

    /** A contrast agent mentioned as a request (EN / PT / ES, common abbreviations). */
    private const CONTRAST_POS = '\b(with and without (iv |intravenous )?(contrast|gadolinium)|with (iv |intravenous |oral and iv |iv and oral )?(contrast|gadolinium|gad)|w\/ ?(iv )?(contrast|con|gad)|contrast[- ]enhanced|post-?contrast|gadolinium[- ]enhanced|enhanced ct|ct c\+|com (e sem )?contraste|c\/ ?contraste|contrastad[oa]|con (y sin )?(medio de )?contraste|contraste (ev|iv|endovenoso|intravenoso|venoso)|com gadol[ií]nio|con gadolinio|gadol[ií]nio|gadolinio)\b';

    /** Explicitly without contrast, or a contrast request that is negated in the same statement. */
    private const CONTRAST_NEG = '\b(without (iv |intravenous )?(contrast|gadolinium)|w\/o ?(iv )?(contrast|con)|wo contrast|non-?contrast(ed)?|noncontrast|unenhanced|no (iv |intravenous )?(contrast|gadolinium)( (is )?(needed|required|requested|indicated))?|(iv |intravenous )?contrast (is |was )?not (requested|needed|required|indicated|to be given)|do not (give|use|administer) (iv )?contrast|sem contraste|s\/ ?contraste|sem gadol[ií]nio|contraste n[ãa]o (solicitado|indicado|necess[áa]rio)|n[ãa]o (usar|administrar|fazer) contraste|sin (medio de )?contraste|sin gadolinio|contraste no (solicitado|indicado|requerido|necesario)|no (usar|administrar) contraste)\b';

    /** Wording that leaves the decision open ("with or without", "if needed", "at the radiologist's discretion"). */
    private const CONTRAST_AMBIGUOUS = '\b(with or without (iv )?(contrast|gadolinium)|w\/ or w\/o|contrast (if|as) (needed|indicated|required)|contrast per radiologist|(at|per) (the )?radiologist\'?s? discretion|com ou sem contraste|contraste (se|quando) (necess[áa]rio|indicado)|a crit[ée]rio (do|da) radiologista|con o sin contraste|contraste (si|seg[úu]n) (es )?(necesario|indicado|criterio)|a criterio del radi[óo]logo)\b';

    /** Statements about a past reaction or allergy to contrast are safety history, never a request (or a refusal). */
    private const CONTRAST_SAFETY_CONTEXT = '\b(allerg\w*|reaction|reacted|hives|rash|anaphyla\w*|urticaria|alergi\w*|rea[çc][ãa]o|reacci[óo]n|creatinine|creatinina|egfr|tfg|renal function|fun[çc][ãa]o renal|funci[óo]n renal)\b';

    /**
     * Contrast, read statement by statement. The exam line always counts; other statements count only when they are
     * not historical ("prior CT with contrast") and not about a reaction, allergy or renal function. A request that is
     * negated in the same statement ("with IV contrast not requested", "Contraste: no") is a "no". A request and a "no"
     * in the current request → conflicting; open wording ("with or without", "if needed") → conflicting (ambiguous).
     * Not stated → unknown (never read as a request, nor as "no contrast").
     *
     * @return array{value:?string, state:string, excerpt:?string, note?:string}
     */
    public function contrast(string $text, string $examLine): array
    {
        $statements = [trim($examLine)];
        foreach (self::clauses($text) as $c) {
            if (str_contains(trim($examLine), $c['text'])) {
                continue;
            }
            if ($c['kind'] === 'historical') {
                continue;
            }
            $statements[] = $c['text'];
        }
        $pos = $neg = $amb = [];
        foreach ($statements as $st) {
            $st = ' '.preg_replace('/\s+/u', ' ', $st).' ';
            if (! preg_match('/(*UCP)\b(contrast\w*|gad\w*|enhanced|c\+)/iu', $st) || preg_match('/(*UCP)'.self::CONTRAST_SAFETY_CONTEXT.'/iu', $st)) {
                continue;
            }
            if ($m = $this->find($st, self::CONTRAST_AMBIGUOUS)) {
                $amb[] = $m;

                continue;
            }
            // Structured field "Contrast: yes / no" (form data, not a free-text instruction).
            if (preg_match('/(*UCP)\b(?:iv )?contrast(?:e)?(?: requested| solicitado| requerido)?\s*[:=]\s*(yes|no|sim|n[ãa]o|s[íi]|y|n)\b/iu', $st, $fm)) {
                in_array(mb_strtolower($fm[1]), ['yes', 'sim', 'si', 'sí', 'y'], true) ? $pos[] = trim($fm[0]) : $neg[] = trim($fm[0]);
                $st = str_replace($fm[0], ' ', $st);
            }
            // Multiphase ("with and without contrast", "pre and post contrast") is a request for contrast.
            if ($m = $this->find($st, '\b(with and without (iv |intravenous )?(contrast|gadolinium)|w\/ and w\/o( contrast)?|pre[- ]and[- ]post[- ]contrast|com e sem contraste|sem e com contraste|con y sin (medio de )?contraste|sin y con contraste)\b')) {
                $pos[] = $m;
                $st = preg_replace('/'.preg_quote($m, '/').'/iu', ' ', $st, 1);
            }
            while ($m = $this->find($st, self::CONTRAST_NEG)) {
                $neg[] = $m;
                $st = preg_replace('/'.preg_quote($m, '/').'/iu', ' ', $st, 1);
            }
            if ($m = $this->find($st, self::CONTRAST_POS)) {
                // A request negated right before or after it in the same statement is a "no".
                $at = mb_stripos($st, $m);
                $before = mb_substr($st, max(0, $at - 30), min(30, $at));
                $after = mb_substr($st, $at + mb_strlen($m), 30);
                if (preg_match('/(*UCP)\b(not|no need for|do not|don\'t|n[ãa]o|nao|sem necessidade de|sin necesidad de)\s+(\w+\s+){0,2}$/iu', $before)
                    || preg_match('/(*UCP)^\W*(is |was |are )?(not|no|n[ãa]o|nao)\b/iu', $after)) {
                    $neg[] = trim($m.' '.mb_substr($after, 0, 20));
                } else {
                    $pos[] = $m;
                }
            }
        }
        if ($amb) {
            return ['value' => null, 'state' => 'conflicting', 'excerpt' => implode(' / ', $amb), 'note' => 'ambiguous wording: the use of contrast is left open — clarify with the requesting physician'];
        }

        return match (true) {
            $pos && $neg => ['value' => null, 'state' => 'conflicting', 'excerpt' => implode(' / ', array_unique([...$pos, ...$neg]))],
            (bool) $neg => ['value' => 'none', 'state' => 'documented', 'excerpt' => $neg[0]],
            // The agent named in the request (gadolinium vs iodinated) is kept: a CT "with gadolinium" never matches an
            // iodinated protocol, and a type that is not stated stays "requested".
            (bool) $pos => ['value' => match (true) {
                (bool) preg_match('/(*UCP)gad/iu', implode(' ', $pos)) => 'gadolinium',
                (bool) preg_match('/(*UCP)\b(iodinated|iodado|yodado)\b/iu', implode(' ', $pos).' '.$examLine) => 'iodinated',
                default => 'requested',
            }, 'state' => 'documented', 'excerpt' => $pos[0]],
            default => ['value' => null, 'state' => 'unknown', 'excerpt' => null],
        };
    }

    /** Fields that must be known before a protocol can be proposed. */
    public static function missing(array $fields): array
    {
        return array_values(array_filter(['modality', 'body_region', 'indication'], fn ($k) => ($fields[$k]['state'] ?? 'unknown') !== 'documented' && ($fields[$k]['state'] ?? '') !== 'verified'));
    }

    public static function conflicts(array $fields): array
    {
        return array_keys(array_filter($fields, fn ($f) => ($f['state'] ?? null) === 'conflicting'));
    }

    private function pick(string $t, array $patterns): array
    {
        $hits = [];
        foreach ($patterns as $value => $p) {
            if ($m = $this->find($t, $p)) {
                $hits[$value] = $m;
            }
        }
        if (count($hits) > 1) {
            return ['value' => null, 'state' => 'conflicting', 'excerpt' => implode(' / ', $hits), 'candidates' => array_keys($hits)];
        }

        return $hits ? ['value' => array_key_first($hits), 'state' => 'documented', 'excerpt' => reset($hits)] : ['value' => null, 'state' => 'unknown', 'excerpt' => null];
    }

    private function find(string $t, string $p): ?string
    {
        return preg_match('/(*UCP)'.$p.'/iu', $t, $m) ? trim($m[0]) : null;
    }

    private function sentence(string $t, string $lead): ?string
    {
        // Stops at the end of the sentence, but not at the period of a title ("Dr. Silva", "Dra. Lima").
        return preg_match('/(*UCP)\b'.$lead.'\b\s*[:\-]?\s*((?:\b(?:Dra?|Profa?|Mrs?|Ms|Sra?)\.\s?|[^.;\n]){3,200})/iu', $t, $m) ? trim($m[0]) : null;
    }
}
