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
            'id' => 'mr.mesial_temporal', 'when' => ['MR', 'Head'], 'trigger' => '\b(encephalitis|herpe(s|tic)|hsv|encefalite|encefalitis)\b',
            'text' => 'Targeted coverage of the mesial temporal lobes (for example coronal T2/FLAIR and diffusion-weighted imaging), for the radiologist\'s discussion. This concerns the temporal lobes of the brain, not a temporal bone protocol.',
            'rationale' => 'The documented clinical question (suspected herpetic encephalitis) concerns the mesial temporal lobes.',
            'refs' => ['acr-mri-accreditation-head'],
        ],
        [
            'id' => 'ct.question_divergence', 'when' => ['CT', 'Abdomen/Pelvis'], 'trigger' => '\b(renal mass|mass characteri[sz]ation|stone|colic|c[áa]lculo|lit[íi]ase|massa renal|c[óo]lico|caracteriza[çc][ãa]o)\b',
            'text' => 'The base single-phase protocol may not answer this clinical question (contrast and phases): route to the radiologist to confirm the acquisition plan.',
            'rationale' => 'The documented indication asks a question the base protocol may not be designed for; the system does not choose phases or contrast.',
            'refs' => [],
        ],
        [
            'id' => 'xr.mortise', 'when' => ['XR', 'Ankle'], 'trigger' => '.',
            'text' => 'A mortise view may be discussed as a complement to the standard ankle views (no reviewed institutional radiography protocol is available).',
            'rationale' => 'Ankle radiography: complementary views are a professional choice; listed for discussion only.',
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
            'requested' => trim(($modality ?? '?').' · '.($region ?? '?').' · '.($val('laterality') ?? '')),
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

        $map = self::BASE[$modality.'|'.$region] ?? null;
        $code = $map ? (($val('contrast_requested') === 'none') ? ($map['noContrast'] ?? $map['code']) : $map['code']) : null;
        $protocol = $code ? Protocol::where('institution_id', $order->institution_id)->where('code', $code)->first() : null;
        if ($protocol) {
            $p['base'] = ['protocolId' => $protocol->id, 'code' => $protocol->code, 'name' => $protocol->name, 'status' => $protocol->status,
                'version' => $protocol->version ?? null, 'selectable' => $protocol->isActive()];
            if (! $protocol->isActive()) {
                $p['limitations'][] = __('The matching base protocol is DRAFT and cannot be used for acquisition until it is clinically reviewed and approved.');
            }
        } else {
            $p['limitations'][] = __('No reviewed institutional protocol matches this request; nothing is proposed as a base protocol.');
        }

        foreach (self::MODULES as $m) {
            if ($m['when'] === [$modality, $region] && preg_match('/(*UCP)'.$m['trigger'].'/iu', $question.' '.$order->raw_text)) {
                $p['adaptations'][] = ['id' => $m['id'], 'text' => __($m['text']), 'rationale' => __($m['rationale']), 'refs' => $m['refs'], 'status' => 'proposed'];
            }
        }
        if ($modality === 'US' && $region === 'Wrist') {
            $p['limitations'][] = __('No reviewed technical guidance for this ultrasound examination is available: confirm the approach with the radiologist.');
        }
        if ($modality === 'MR') {
            $p['safety'][] = __('MRI safety screening applies (MRI Safety Navigator). No implant or device is cleared by this proposal.');
        }
        if ($val('contrast_requested') === 'requested' || $modality === 'CT' && $code === 'CT-AP-IV') {
            $p['safety'][] = __('Contrast safety follows the deterministic screening and clinician review; this proposal never authorizes contrast.');
        }

        return $p;
    }
}
