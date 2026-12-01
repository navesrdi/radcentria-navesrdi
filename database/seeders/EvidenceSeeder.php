<?php

namespace Database\Seeders;

use App\Models\EvidenceSource;
use Illuminate\Database\Seeder;

/**
 * Curated evidence cards — status DRAFT until reviewed by the team radiologist (docs/REVIEW.md).
 * URLs were checked on 2026-11-30 (HTTP 200).
 */
class EvidenceSeeder extends Seeder
{
    public function run(): void
    {
        $cards = json_decode(file_get_contents(database_path('seeders/data/evidence.json')), true, flags: JSON_THROW_ON_ERROR);
        foreach ($cards as $c) {
            EvidenceSource::updateOrCreate(['id' => $c['id']], $c + [
                'accessed_on' => '2026-11-30',
                'status' => 'DRAFT',
                'reviewer' => null,
                'url_status' => 'ok',
            ]);
        }
        // Knowledge Hub metadata (Sprint 5) and the MRI / gadolinium reference sources (link-only, DRAFT).
        EvidenceSource::whereIn('id', ['acr-contrast-allergic-like', 'acr-contrast-premedication', 'acr-contrast-pc-aki', 'acr-contrast-metformin', 'acr-contrast-pregnancy'])
            ->update(['category' => 'guideline', 'modality' => 'CT']);
        EvidenceSource::where('id', 'niddk-egfr-adults')->update(['category' => 'guideline']);
        EvidenceSource::whereIn('id', ['radiologyinfo-contrast', 'radiologyinfo-ct-abdomen'])->update(['category' => 'patient_education']);
        $acrHead = (require database_path('migrations/2026_12_04_000100_create_imaging_orders.php'))::ACR_HEAD;
        EvidenceSource::updateOrCreate(['id' => $acrHead['id']], $acrHead + ['accessed_on' => '2026-12-01', 'status' => 'DRAFT', 'reviewer' => null, 'url_status' => 'ok']);
        foreach (json_decode(file_get_contents(database_path('seeders/data/knowledge-sprint5.json')), true, flags: JSON_THROW_ON_ERROR) as $c) {
            EvidenceSource::updateOrCreate(['id' => $c['id']], $c + ['accessed_on' => '2026-12-01', 'status' => 'DRAFT', 'reviewer' => null, 'url_status' => 'ok']);
        }
    }
}
