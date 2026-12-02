<?php

namespace App\Domain\Orders;

use App\Models\ImagingOrder;
use App\Models\Protocol;

/**
 * Protocol Intelligence (DRAFT, deterministic). From the interpreted order and the institution's catalog it prepares
 * a Protocol Proposal for a professional: the requested exam, the clinical question, a base protocol that EXISTS in
 * the catalog (never invented), optional adaptations each with its own rationale and references, missing
 * information, limitations and the safety reviews that still apply. It never authorizes contrast, clears an implant,
 * gives doses or scanner parameters, changes laterality or the order, confirms consent, authorizes acquisition, or
 * marks anything resolved. Adaptations are suggestions for discussion (DRAFT until clinical review).
 */
class ProtocolIntelligence
{
    /** Base protocol per modality + region (codes that exist in the seeded catalog). */
    private const BASE = [
        'CT|Abdomen/Pelvis' => ['code' => 'CT-AP-IV', 'noContrast' => 'CT-AP-NC'],
        'CT|Head' => ['code' => 'CT-HEAD-NC', 'noContrast' => 'CT-HEAD-NC'],
        'MR|Head' => ['code' => 'MR-BRAIN-DRAFT', 'noContrast' => 'MR-BRAIN-DRAFT'],
        'XR|Ankle' => ['code' => null],
        'US|Wrist' => ['code' => null],
    ];

    /** Adaptation modules (DRAFT): triggered only by the documented clinical question. */
    private const MODULES = [
        [
            'id' => 'mr.mesial_temporal', 'when' => ['MR', 'Head'], 'category' => 'encephalitis', 'trigger' => '\b(encephalitis|herpe(s|tic)|hsv|encefalite|encefalitis)\b',
            'text' => 'Targeted coverage of the mesial temporal lobes (for example coronal T2/FLAIR and diffusion-weighted imaging), for the radiologist\'s discussion. This concerns the temporal lobes of the brain, not a temporal bone protocol.',
            'rationale' => 'The documented clinical question (suspected herpetic encephalitis) concerns the mesial temporal lobes.',
            // The ACR accreditation article covers MRI technical parameters, not encephalitis: it is not shown as support
            // for this indication. No reviewed source addressing the indication is in the catalog (DRAFT).
            'refs' => [],
        ],
        // Renal questions are told apart: a mass, a suspected stone, hematuria and the follow-up of a known lesion are
        // different clinical questions and are never grouped under one protocol. None of them chooses phases or contrast.
        [
            'id' => 'ct.question_divergence', 'when' => ['CT', 'Abdomen/Pelvis'], 'category' => 'renal_mass', 'trigger' => '\b(renal mass|kidney mass|mass characteri[sz]ation|massa renal|n[óo]dulo renal|caracteriza[çc][ãa]o|masa renal)\b',
            'text' => 'Renal mass characterization: the base single-phase protocol may not answer this clinical question (contrast and phases): route to the radiologist to confirm the acquisition plan.',
            'rationale' => 'The documented indication asks a question the base protocol may not be designed for; the system does not choose phases or contrast.',
            'refs' => [],
        ],
        [
            'id' => 'ct.stone', 'when' => ['CT', 'Abdomen/Pelvis'], 'category' => 'urinary_stone', 'trigger' => '\b(stones?|urolithiasis|nephrolithiasis|renal colic|ureteral|c[áa]lculo|lit[íi]ase|c[óo]lica renal|litiasis|c[óo]lico renal)\b',
            'text' => 'Suspected urinary stone: this is a different question from a routine contrast-enhanced abdomen; the radiologist decides the acquisition plan.',
            'rationale' => 'The documented question concerns urinary stones; the system does not choose contrast, phases or dose.',
            'refs' => [],
        ],
        [
            'id' => 'ct.hematuria', 'when' => ['CT', 'Abdomen/Pelvis'], 'category' => 'hematuria', 'trigger' => '\b(hematuria|haematuria|hemat[úu]ria)\b',
            'text' => 'Hematuria work-up: the urinary tract evaluation differs from the base single-phase protocol; route to the radiologist to confirm the acquisition plan.',
            'rationale' => 'The documented question (hematuria) may need an acquisition the base protocol is not designed for; the system does not choose phases.',
            'refs' => [],
        ],
        [
            'id' => 'ct.known_lesion', 'when' => ['CT', 'Abdomen/Pelvis'], 'category' => 'known_lesion_followup', 'trigger' => '\b(follow-?up of (a |the )?(known )?(renal |kidney )?(lesion|cyst|mass)|known (renal )?(lesion|cyst)|seguimento de (les[ãa]o|cisto)|control de (lesi[óo]n|quiste))\b',
            'text' => 'Follow-up of a known lesion: compare with the prior examination and its protocol; the radiologist confirms whether the same acquisition is appropriate.',
            'rationale' => 'A follow-up question depends on the prior study, which RadCentria does not have here.',
            'refs' => [],
        ],
        [
            // Complementary views only when an acute injury is documented in a current clause, never from one isolated word.
            'id' => 'xr.mortise', 'when' => ['XR', 'Ankle'], 'category' => 'acute_ankle_trauma', 'trigger' => '\b(trauma|injury|injured|inversion|sprain(ed)?|twist(ed)?|fall|fell|entorse|tor[çc][ãa]o|queda|esguince|ca[íi]da|torcedura)\b',
            'text' => 'A mortise view may be discussed as a complement to the standard ankle views (no reviewed institutional radiography protocol is available).',
            'rationale' => 'An acute ankle injury is documented; complementary views are a professional choice, listed for discussion only.',
            'refs' => [],
        ],
    ];

    public function propose(ImagingOrder $order): array
    {
        $f = $order->fields ?? [];
        $val = fn (string $k) => in_array($f[$k]['state'] ?? null, ['documented', 'verified'], true) ? $f[$k]['value'] : null;
        $modality = $val('modality');
        $region = $val('body_region');
        $indication = (string) ($val('indication') ?? '');
        $hypothesis = (string) ($val('hypothesis') ?? '');
        // The hypothesis is usually quoted inside the indication: show it once.
        $question = $hypothesis !== '' && mb_stripos($indication, $hypothesis) !== false ? $indication : trim($indication.' '.$hypothesis);
        $missing = OrderInterpreter::missing($f);
        $conflicts = OrderInterpreter::conflicts($f);

        $p = [
            'orderVersion' => $order->version, 'status' => 'proposed', 'generator' => 'deterministic rules (DRAFT, not clinically reviewed)',
            'requested' => implode(' · ', array_filter([$modality ?? '?', $region ?? '?', $val('laterality')])),
            'question' => trim($question) ?: null,
            'base' => null, 'adaptations' => [], 'missing' => $missing, 'conflicts' => $conflicts,
            'questions' => [], 'limitations' => [], 'safety' => [], 'decision' => null, 'generatedAt' => now()->toIso8601String(),
        ];
        foreach ($missing as $m) {
            $p['questions'][] = __('Please clarify the :field of the request with the requesting physician.', ['field' => __(str_replace('_', ' ', $m))]);
        }
        foreach ($conflicts as $c) {
            $p['questions'][] = __('The request states conflicting values for :field: clarify with the requesting physician.', ['field' => __(str_replace('_', ' ', $c))]);
        }
        if ($missing || $conflicts) {
            $p['status'] = 'needs_info';
            $p['limitations'][] = __('No protocol is proposed while essential information is missing or conflicting.');

            return $p;
        }

        // Read in context: negated and historical statements are listed and never trigger an adaptation.
        $clauses = OrderInterpreter::clauses((string) $order->raw_text);
        $p['context'] = [
            'negated' => array_values(array_map(fn ($c) => $c['text'], array_filter($clauses, fn ($c) => $c['kind'] === 'negated'))),
            'historical' => array_values(array_map(fn ($c) => $c['text'], array_filter($clauses, fn ($c) => $c['kind'] === 'historical'))),
            'uncertain' => array_values(array_map(fn ($c) => $c['text'], array_filter($clauses, fn ($c) => $c['kind'] === 'uncertain'))),
        ];

        $map = self::BASE[$modality.'|'.$region] ?? null;
        $contrast = $val('contrast_requested');
        // The absence of contrast information is never read as a request for contrast (nor as "no contrast"): when the
        // catalog has distinct contrast / non-contrast bases, nothing is chosen until the requester clarifies.
        if ($map && $contrast === null && ($map['noContrast'] ?? $map['code']) !== $map['code']) {
            $p['status'] = 'needs_info';
            $p['questions'][] = __('The request does not state whether IV contrast is requested: clarify with the requesting physician. RadCentria does not assume either way.');
            $p['limitations'][] = __('No base protocol is chosen while the use of contrast is not stated.');
            $p['candidates'] = Protocol::where('institution_id', $order->institution_id)->whereIn('code', [$map['code'], $map['noContrast']])
                ->get()->map(fn ($x) => ['code' => $x->code, 'name' => $x->name, 'status' => $x->status])->values()->all();
            $map = null;
        } elseif ($map && $contrast === null) {
            $p['questions'][] = __('The request does not state whether contrast is requested; the only matching base protocol is shown for review.');
        }
        $code = $map ? ($contrast === 'none' ? ($map['noContrast'] ?? $map['code']) : $map['code']) : null;
        $protocol = $code ? Protocol::where('institution_id', $order->institution_id)->where('code', $code)->first() : null;
        // The base must agree with the contrast the order states, whatever the mapping says (e.g. a head CT WITH
        // contrast must never receive the non-contrast head protocol).
        if ($protocol && $contrast !== null && ! OrderCaseCheck::contrastMatches($contrast, $protocol->contrast)) {
            $p['status'] = 'review_required';
            $p['limitations'][] = __('No protocol in the institution catalog matches the stated contrast (:c): :code uses :pc. Nothing is proposed as a base protocol; route to the radiologist.', [
                'c' => OrderCaseCheck::orderContrastLabel($contrast), 'code' => $protocol->code, 'pc' => OrderCaseCheck::contrastLabel($protocol->contrast),
            ]);
            $protocol = null;
            $code = null;
        }
        if ($protocol) {
            $p['base'] = ['protocolId' => $protocol->id, 'code' => $protocol->code, 'name' => $protocol->name, 'status' => $protocol->status,
                'version' => $protocol->version ?? null, 'selectable' => $protocol->isActive()];
            if (! $protocol->isActive()) {
                $p['limitations'][] = __('The matching base protocol is DRAFT and cannot be used for acquisition until it is clinically reviewed and approved.');
            }
        } elseif (! in_array($p['status'], ['needs_info', 'review_required'], true)) {
            $p['limitations'][] = __('No reviewed institutional protocol matches this request; nothing is proposed as a base protocol.');
        }

        // Adaptations are triggered only by CURRENT (or uncertain: "rule out", "suspected") statements, never by a
        // negated ("no clinical suspicion of …") or historical ("previous …") one.
        $current = OrderInterpreter::currentText((string) $order->raw_text);
        foreach (self::MODULES as $m) {
            if ($m['when'] === [$modality, $region] && preg_match('/(*UCP)'.$m['trigger'].'/iu', $current)) {
                $p['adaptations'][] = ['id' => $m['id'], 'text' => __($m['text']), 'rationale' => __($m['rationale']), 'refs' => $m['refs'], 'status' => 'proposed', 'category' => $m['category']];
            }
        }
        if ($modality === 'US' && $region === 'Wrist') {
            $p['limitations'][] = __('No reviewed technical guidance for this ultrasound examination is available: confirm the approach with the radiologist.');
        }
        if ($modality === 'MR') {
            $p['safety'][] = __('MRI safety screening applies (MRI Safety Navigator). No implant or device is cleared by this proposal.');
        }
        if (in_array($val('contrast_requested'), ['requested', 'gadolinium', 'iodinated'], true) || $modality === 'CT' && $code === 'CT-AP-IV') {
            $p['safety'][] = __('Contrast safety follows the deterministic screening and clinician review; this proposal never authorizes contrast.');
        }

        return $p;
    }
}
