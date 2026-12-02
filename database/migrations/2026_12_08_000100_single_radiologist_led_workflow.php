<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * 2026-12-02 unification (data only, additive, idempotent): one clinical model — patient-centered, radiologist-led,
 * AI-assisted. Every institution uses the same workflow value; the protocol actor setting is normalized to the
 * radiologist (the code enforces it anyway); the fictitious demo institutions get neutral names. Cases, facts,
 * decisions and audit history are untouched. Slugs (internal) are unchanged.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('institutions')->where('preset', '!=', 'physician_first')->update(['preset' => 'physician_first']);
        foreach (['institutions', 'sandbox_settings'] as $table) {
            if (! DB::getSchemaBuilder()->hasTable($table)) {
                continue;
            }
            foreach (DB::table($table)->whereNotNull('settings')->get(['id', 'settings']) as $row) {
                $s = json_decode((string) $row->settings, true);
                if (is_array($s) && isset($s['protocol_assignment_actor']) && $s['protocol_assignment_actor'] !== 'radiologist') {
                    $s['protocol_assignment_actor'] = 'radiologist';
                    DB::table($table)->where('id', $row->id)->update(['settings' => json_encode($s)]);
                }
            }
        }
        DB::table('institutions')->where('slug', 'demo-us')->update(['name' => 'RadCentria Medical Center']);
        DB::table('institutions')->where('slug', 'demo-sp')->update(['name' => 'RadCentria Partner Hospital']);
    }

    public function down(): void
    {
        // Names only; the workflow unification is not reverted by a migration (revert the release instead).
        DB::table('institutions')->where('slug', 'demo-us')->update(['name' => 'US Medical Center']);
        DB::table('institutions')->where('slug', 'demo-sp')->update(['name' => 'Brazilian Medical Center']);
    }
};
