<?php

use App\Domain\Protocols\ModalityLibrary;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Data only (additive): synthetic DRAFT placeholder entries for MR, US and XR in each institution's protocol
 * library, to demonstrate the multimodality structure. DRAFT entries are never selectable (the workflow requires
 * APPROVED protocols) and never returned to Marie. Rollback removes exactly these codes.
 */
return new class extends Migration
{
    public function up(): void
    {
        $now = now();
        foreach (DB::table('institutions')->pluck('id') as $institutionId) {
            foreach (ModalityLibrary::PLACEHOLDERS as $p) {
                $exists = DB::table('protocols')->where('institution_id', $institutionId)->where('code', $p['code'])->exists();
                if ($exists) {
                    continue;
                }
                DB::table('protocols')->insert($p + [
                    'institution_id' => $institutionId,
                    'indications' => ModalityLibrary::PLACEHOLDER_INDICATION,
                    'notes' => ModalityLibrary::PLACEHOLDER_NOTES,
                    'status' => 'DRAFT',
                    'standing_eligible' => false,
                    'is_synthetic' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }
    }

    public function down(): void
    {
        DB::table('protocols')->whereIn('code', array_column(ModalityLibrary::PLACEHOLDERS, 'code'))->where('status', 'DRAFT')->delete();
    }
};
