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
        'Ankle' => '\b(ankle|tornozelo|tobillo)\b',
        'Wrist' => '\b(wrist|carpal tunnel|punho|t[úu]nel do carpo|mu[ñn]eca|t[úu]nel carpiano)\b',
    ];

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

        // Laterality: never inferred; both sides stated → conflicting.
        $left = $this->find($t, '\b(left|esquerd[oa]|izquierd[oa])\b');
        $right = $this->find($t, '\b(right|direit[oa]|derech[oa])\b');
        $f['laterality'] = match (true) {
            $left && $right => ['value' => null, 'state' => 'conflicting', 'excerpt' => $left.' / '.$right],
            (bool) $left => ['value' => 'left', 'state' => 'documented', 'excerpt' => $left],
            (bool) $right => ['value' => 'right', 'state' => 'documented', 'excerpt' => $right],
            default => ['value' => null, 'state' => 'unknown', 'excerpt' => null],
        };

        $with = $this->find($examLine, '\b(with (iv )?(contrast|gadolinium)|com contraste|con contraste|contrast-enhanced|post-?contrast|gadol[ií]nio|gadolinio)\b');
        $without = $this->find($examLine, '\b(without (iv )?contrast|non-?contrast|sem contraste|sin contraste)\b');
        $f['contrast_requested'] = match (true) {
            $with && $without => ['value' => null, 'state' => 'conflicting', 'excerpt' => $with.' / '.$without],
            (bool) $without => ['value' => 'none', 'state' => 'documented', 'excerpt' => $without],
            (bool) $with => ['value' => 'requested', 'state' => 'documented', 'excerpt' => $with],
            default => ['value' => null, 'state' => 'unknown', 'excerpt' => null],
        };

        // Clinical indication / hypothesis (kept as stated; "suspected" stays suspected).
        $ind = $this->sentence($t, '(indication|clinical (question|information)|reason|indica[çc][ãa]o|motivo|indicaci[óo]n|hip[óo]tese|hip[óo]tesis|suspected|suspeita de|sospecha de|rule out|r\/o|evaluate for)');
        $f['indication'] = $ind ? ['value' => $ind, 'state' => 'documented', 'excerpt' => $ind] : ['value' => null, 'state' => 'unknown', 'excerpt' => null];
        $hyp = $this->find($t, '\b(suspected [a-z\- ]{3,40}|suspeita de [a-zçãéíóú\- ]{3,40}|sospecha de [a-zñáéíóú\- ]{3,40}|rule out [a-z\- ]{3,40})');
        $negated = $hyp && preg_match('/\b(no evidence of|without signs of|ruled out|sem sinais de|nega|descartad[oa]|sin signos de)\b/iu', $t);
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
