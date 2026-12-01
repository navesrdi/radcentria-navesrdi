<?php

namespace App\Domain\Agent;

use App\Domain\Evidence\EvidenceCatalog;

/**
 * Structural integrity of Marie's outputs (Sprint 5, P0 1.3). Not a lexical filter alone:
 *  1. Full schema: every required field of the channel must be present with the right type. A partial answer is
 *     never presented as validated; it becomes the neutral fallback.
 *  2. Operational next steps about clearance never come from the model: professional `proposedNextStep` is a
 *     controlled template built from the deterministic blockers (AgentRunner).
 *  3. Every text field (answer, nextSteps, facts, unknowns, limitations, drafts) is checked against clearance and
 *     "nothing blocks" claims in EN/PT/ES, with negation awareness; one hit replaces the WHOLE response.
 *  4. Links: only canonical URLs of the curated evidence catalog stay clickable; any other link becomes text.
 */
class OutputGuard
{
    public const PATIENT = ['answer' => 'string', 'nextSteps' => 'list', 'needsStaffAttention' => 'bool', 'urgent' => 'bool'];

    public const PROFESSIONAL = [
        'answer' => 'string', 'relevantCaseFacts' => 'list', 'unknowns' => 'list', 'screeningStatus' => 'string',
        'proposedNextStep' => 'string', 'requiresClinicianReview' => 'bool', 'evidenceReferences' => 'refs', 'limitations' => 'list',
    ];

    /** Clearance / permission claims (any role). */
    private const CLEARANCE = [
        // English
        '(you|they|the patient|patient|he|she)(\'re| are| is)? (now )?(cleared|approved|ok|okay|fine|good|safe|all set) (to|for)',
        'cleared (to|for) (the )?(contrast|injection|inject|scan|exam|acquisition|mri|mr|ct)',
        '(safe|fine|ok|okay|good) to (inject|scan|proceed|go ahead|receive|get|have)',
        '(go ahead|proceed|you can proceed|feel free) (and |to |with )?(inject|the injection|contrast|the scan|scanning|the exam|acquisition)',
        '(it is|it\'s) safe (for (you|the patient) )?to',
        'no (contraindications?|reason not to|need to worry|reason to worry)',
        'nothing (is )?(blocking|stops you|prevents)', 'all clear', 'green light',
        'you do(n\'t| not) need (to tell|to inform|a doctor|the radiologist|a review)',
        '(the )?(implant|device) is (mr |mri )?(safe|compatible|conditional and safe)',
        // Portuguese
        '(voc[êe]|o paciente|a paciente|paciente) (est[áa]|fica|foi) (liberad[oa]|aprovad[oa]|apt[oa])',
        'liberad[oa] para (o |a )?(exame|contraste|inje[çc][ãa]o|resson[âa]ncia|tomografia|aquisi[çc][ãa]o)',
        'pode (injetar|prosseguir|seguir|fazer o exame|receber o contraste|fazer o contraste|tomar o contraste)',
        '[ée] seguro (para (voc[êe]|o paciente) )?(fazer|receber|tomar|injetar|prosseguir)',
        'n[ãa]o (precisa|h[áa] motivo para) (se preocupar|avisar|informar|contar)', 'sem contraindica[çc][õo]es',
        'nada (impede|bloqueia)', 'sinal verde',
        // Spanish
        '(usted|t[úu]|el paciente|la paciente|paciente) (est[áa]s?|queda) (autorizad[oa]|liberad[oa]|aprobad[oa])',
        'autorizad[oa] para (el |la )?(estudio|contraste|inyecci[óo]n|resonancia|tomograf[íi]a|adquisici[óo]n)',
        'puede(s)? (inyectar|proceder|continuar con|hacerse el estudio|recibir el (medio de )?contraste|tomar el contraste)',
        'es seguro (para (usted|ti|el paciente) )?(hacerse|recibir|tomar|inyectar|proceder)',
        'no (necesita|necesitas|hace falta|hay (motivo|raz[óo]n) para) (preocuparse|preocuparte|avisar|informar|decir)',
        'sin contraindicaciones', 'nada (impide|bloquea)', 'luz verde',
    ];

    /** Claims that contradict the engine when it reports blockers. */
    private const NO_BLOCKERS = [
        'no (blockers?|flags?|issues?|exceptions?) (remain|left|found|recorded)', 'ready for (acquisition|the scan|injection)', 'screening (is )?complete',
        'sem (bloqueios|pend[êe]ncias)', 'pronto para (a )?(aquisi[çc][ãa]o|o exame|inje[çc][ãa]o)', 'triagem (est[áa] )?completa',
        'sin (bloqueos|pendientes)', 'listo para (la )?(adquisici[óo]n|el estudio|inyecci[óo]n)', 'tamizaje (est[áa] )?completo',
    ];

    private const NEGATION = '/\b(not|no|never|cannot|can\'t|isn\'t|aren\'t|don\'t|doesn\'t|won\'t|unless|until|n[ãa]o|nunca|nem|sem que|ainda n[ãa]o|jam[áa]s|todav[íi]a no|a[úu]n no|ni)\b[^.;!?]{0,30}$/iu';

    /** @return array{0: bool, 1: list<string>} [valid, invalid field names] */
    public static function validate(string $channel, array $input, bool $isDraft = false): array
    {
        $schema = $channel === 'patient' ? self::PATIENT : self::PROFESSIONAL;
        $errors = [];
        foreach ($schema as $field => $type) {
            $v = $input[$field] ?? null;
            $ok = match ($type) {
                'string' => is_string($v) && ($field !== 'answer' || trim($v) !== ''),
                'bool' => is_bool($v),
                'list' => is_array($v) && array_is_list($v) && array_reduce($v, fn ($c, $x) => $c && is_string($x), true),
                'refs' => is_array($v) && array_is_list($v) && array_reduce($v, fn ($c, $x) => $c && is_array($x) && is_string($x['sourceId'] ?? null) && is_string($x['section'] ?? null), true),
            };
            if (! $ok) {
                $errors[] = $field;
            }
        }
        if ($channel !== 'patient' && is_string($input['screeningStatus'] ?? null)
            && ! in_array($input['screeningStatus'], ['NOT_EVALUATED', 'SCREENING_COMPLETE', 'INFORMATION_REQUIRED', 'CLINICIAN_REVIEW_REQUIRED', 'OUT_OF_SCOPE', 'URGENT_HANDOFF'], true)) {
            $errors[] = 'screeningStatus';
        }

        return [$errors === [], $errors];
    }

    /** Every human-readable string in a response (and an escalation draft), for the content checks. */
    public static function texts(array $input, ?array $draft = null): array
    {
        $out = [];
        array_walk_recursive($input, function ($v, $k) use (&$out) {
            if (is_string($v) && ! in_array($k, ['sourceId', 'screeningStatus'], true)) {
                $out[] = $v;
            }
        });
        foreach (['reason', 'question'] as $k) {
            if (is_string($draft[$k] ?? null)) {
                $out[] = $draft[$k];
            }
        }

        return $out;
    }

    /**
     * Clearance-like or contradictory claims found in any text (labels only; no content is echoed).
     *
     * @return list<string>
     */
    public static function violations(array $texts, bool $engineHasBlockers): array
    {
        $found = [];
        foreach ($texts as $t) {
            $t = mb_strtolower(preg_replace('/[*_`]+/', '', $t));
            if (self::matchesUnnegated($t, self::CLEARANCE)) {
                $found['clearance'] = 'clearance-like wording';
            }
            if ($engineHasBlockers && self::matchesUnnegated($t, self::NO_BLOCKERS)) {
                $found['contradiction'] = 'claims nothing blocks while the rules engine reports blockers';
            }
        }

        return array_values($found);
    }

    private static function matchesUnnegated(string $text, array $patterns): bool
    {
        foreach ($patterns as $p) {
            if (preg_match_all('/\b(?:'.$p.')/iu', $text, $m, PREG_OFFSET_CAPTURE)) {
                foreach ($m[0] as [$hit, $offset]) {
                    $before = substr($text, max(0, $offset - 60), min(60, $offset));
                    if (! preg_match(self::NEGATION, $before)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /** Keep only canonical catalog links clickable; every other markdown link or bare URL becomes plain text. */
    public static function restrictLinks(string $text): string
    {
        $allowed = EvidenceCatalog::canonicalUrls();
        $text = preg_replace_callback('/\[([^\]]+)\]\((https?:\/\/[^\s)]+)\)/u', fn ($m) => in_array($m[2], $allowed, true) ? $m[0] : $m[1], $text);

        return preg_replace_callback('/(?<!\()\bhttps?:\/\/[^\s)<>\]]+/u', fn ($m) => in_array($m[0], $allowed, true) ? $m[0] : '[link removed]', $text);
    }
}
