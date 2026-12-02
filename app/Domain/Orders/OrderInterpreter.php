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
        'US' => '\b(ultrasound|sonograph(y)?|us (of|wrist|abdomen|carpal)|ultrassom|ultrassonografia|ecografia|ecograf[íi]a|ultrasonido)\b',
    ];

    private const REGION = [
        'Head' => '\b(brain|head|cranial|enc[ée]falo|cr[âa]nio|cerebr\w*|cabe[çc]a|cerebro)\b',
        'Abdomen/Pelvis' => '\b(abdomen( and| e| y)? pelvis|abdome( e)? pelve|abdomen y pelvis|abdominopelvic|abdominal and pelvic)\b',
        // Abdomen alone is a different request: never widened to abdomen + pelvis.
        'Abdomen' => '\b(abdomen|abdome|abd[óo]men)\b(?!( and| e| y)? (pelvis|pelve))',
        'Ankle' => '\b(ankle|tornozelo|tobillo)\b',
        'Wrist' => '\b(wrist|carpal tunnel|punho|t[úu]nel do carpo|mu[ñn]eca|t[úu]nel carpiano)\b',
    ];

    /** Markers of clause context (EN / PT / ES). Checked on each clause separately, never on the whole text. */
    private const NEGATED = '\b(no|not|without|denies|denied|negative for|ruled out|no evidence of|no (clinical )?suspicion of|no signs of|sem|nega|negou|n[ãa]o h[áa]|descartad[oa]|sem sinais de|sin|niega|no hay|sin signos de)\b';

    private const HISTORICAL = '\b(history of|previous(ly)?|prior|old|healed|status post|s\/p|in (19|20)\d\d|years? ago|hist[óo]ria de|hist[óo]rico de|antecedente( de)?|pr[ée]vi[oa]|anterior|antigo|antiga|hace \d+ años|há \d+ anos|ha \d+ anos)\b';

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
])\s|(indication|indica[çc][ãa]o|indicaci[óo]n)/iu', trim($text), 2)[0] ?? '').' ';
        $f = [];
        $f['modality'] = $this->pick($examLine, self::MODALITY);
        if ($f['modality']['state'] === 'unknown') {
            $f['modality'] = $this->pick($t, self::MODALITY);
        }
        $f['body_region'] = $this->pick($examLine, self::REGION);
        if ($f['body_region']['state'] === 'unknown') {
            $f['body_region'] = $this->pick($t, self::REGION);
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

        $with = $this->find($examLine, '\b(with (iv )?(contrast|gadolinium)|com contraste|con contraste|contrast-enhanced|post-?contrast|gadol[ií]nio|gadolinio)\b');
        $without = $this->find($examLine, '\b(without (iv )?contrast|non-?contrast|sem contraste|sin contraste)\b');
        // A structured "Contrast: yes / no" line (a form field, not a free-text instruction) also counts.
        $field = $this->find($t, '\bcontrast(e)?( requested| solicitado)?\s*:\s*(yes|no|sim|n[ãa]o|s[íi])\b');
        if ($field && ! $with && ! $without) {
            preg_match('/(*UCP):\s*(\w+)/iu', $field, $fm);
            in_array(mb_strtolower($fm[1] ?? ''), ['yes', 'sim', 'si', 'sí'], true) ? $with = $field : $without = $field;
        }
        $f['contrast_requested'] = match (true) {
            $with && $without => ['value' => null, 'state' => 'conflicting', 'excerpt' => $with.' / '.$without],
            (bool) $without => ['value' => 'none', 'state' => 'documented', 'excerpt' => $without],
            (bool) $with => ['value' => 'requested', 'state' => 'documented', 'excerpt' => $with],
            default => ['value' => null, 'state' => 'unknown', 'excerpt' => null],
        };

        // Clinical indication / hypothesis (kept as stated; "suspected" stays suspected).
        $ind = $this->sentence($t, '(indication|clinical (question|information)|reason|indica[çc][ãa]o|motivo|indicaci[óo]n|hip[óo]tese|hip[óo]tesis|suspected|suspeita de|sospecha de|rule out|r\/o|evaluate for)');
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

        $prio = $this->find($t, '\b(stat|urgent|urgente|emergency|emerg[êe]ncia|emergencia|routine|rotina|rutina|eletivo|electivo)\b');
        $f['priority'] = $prio
            ? ['value' => preg_match('/stat|urgent|emerg/iu', $prio) ? 'urgent' : 'routine', 'state' => 'documented', 'excerpt' => $prio]
            : ['value' => null, 'state' => 'unknown', 'excerpt' => null];

        $req = $this->sentence($t, '(requested by|ordering (physician|provider)|solicitante|m[ée]dico solicitante|referring)');
        $f['requester'] = $req ? ['value' => $req, 'state' => 'documented', 'excerpt' => $req] : ['value' => null, 'state' => 'unknown', 'excerpt' => null];

        return $f;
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
