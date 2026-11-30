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
    }
}
