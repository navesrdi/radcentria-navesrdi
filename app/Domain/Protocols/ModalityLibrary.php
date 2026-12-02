<?php

namespace App\Domain\Protocols;

/**
 * Multimodality readiness: which modality modules exist today and which are planned. Nothing here is clinical
 * content. Placeholder library entries are synthetic, DRAFT, never selectable and never used by Marie: the
 * institution must define and approve real protocols (docs/REVIEW.md §G).
 */
class ModalityLibrary
{
    public const MODALITIES = ['CT', 'MR', 'US', 'XR'];

    /** Synthetic placeholder entries that demonstrate the library structure for modalities beyond CT. */
    public const PLACEHOLDERS = [
        ['code' => 'MR-BRAIN-DRAFT', 'name' => 'MR brain (placeholder)', 'modality' => 'MR', 'body_region' => 'Head', 'contrast' => 'none'],
        ['code' => 'US-ABD-DRAFT', 'name' => 'US abdomen (placeholder)', 'modality' => 'US', 'body_region' => 'Abdomen', 'contrast' => 'none'],
        ['code' => 'XR-CHEST-DRAFT', 'name' => 'Chest radiograph (placeholder)', 'modality' => 'XR', 'body_region' => 'Chest', 'contrast' => 'none'],
    ];

    public const PLACEHOLDER_INDICATION = 'Library structure example — synthetic placeholder with no clinical content. Indications, parameters and safety requirements must be defined and approved by the institution.';

    public const PLACEHOLDER_NOTES = 'Not selectable and never used by Marie until an authorized reviewer approves real content.';

    /**
     * Modality modules: status is implemented | planned. "Implemented" still means DRAFT clinical content.
     *
     * @return list<array{key:string, modality:string, title:string, status:string, detail:string}>
     */
    public static function modules(): array
    {
        return [
            ['key' => 'ct-iodinated', 'modality' => 'CT', 'status' => 'implemented', 'title' => 'CT iodinated contrast pre-screening',
                'detail' => 'Deterministic DRAFT rule set, nursing verification, radiologist escalation and the central safety guard.'],
            ['key' => 'mri-safety', 'modality' => 'MR', 'status' => 'implemented', 'title' => 'MRI safety: implants and devices',
                'detail' => 'MRI Safety Navigator: structured implant records, verification by authorized staff, referral to the MR safety team and an explicit radiologist decision on the same guard. Content is DRAFT; nothing is cleared automatically.'],
            ['key' => 'gbca', 'modality' => 'MR', 'status' => 'implemented', 'title' => 'Gadolinium-based contrast screening',
                'detail' => 'Experimental DRAFT module: every gadolinium order needs an explicit radiologist decision; no thresholds or doses are provided.'],
            ['key' => 'xr-positioning', 'modality' => 'XR', 'status' => 'planned', 'title' => 'Radiography positioning and projections',
                'detail' => 'Planned. Technical guidance only from the institution\'s approved protocol library.'],
            ['key' => 'us-prep', 'modality' => 'US', 'status' => 'planned', 'title' => 'Ultrasound preparation',
                'detail' => 'Planned. Patient preparation content would follow the same DRAFT → reviewed workflow.'],
            ['key' => 'equipment', 'modality' => 'ALL', 'status' => 'planned', 'title' => 'Equipment-specific technical guidance',
                'detail' => 'Site-defined. Marie keeps abstaining on acquisition parameters until approved content exists.'],
        ];
    }
}
