<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * AfterSign (independent audit): "no follow-up needed" belongs to ONE signed report version, by identity — never
 * inferred by comparing timestamps (an amendment signed in the same second inherited it). Additive: two nullable
 * columns on report_versions, backfilled from the existing audit events, which name the exact version
 * ("report_v<N>" on that case; version numbers are unique per case and versions are append-only). Idempotent.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('report_versions', 'no_followup_confirmed_at')) {
            Schema::table('report_versions', function (Blueprint $table) {
                $table->timestamp('no_followup_confirmed_at')->nullable();
                $table->foreignId('no_followup_confirmed_by')->nullable()->constrained('users')->nullOnDelete();
            });
        }

        $events = DB::table('audit_events')->where('event_type', 'aftersign.no_followup_confirmed')->whereNotNull('imaging_case_id')
            ->orderBy('id')->get(['imaging_case_id', 'actor_id', 'changed_fields', 'created_at']);
        foreach ($events as $e) {
            $fields = json_decode((string) $e->changed_fields, true);
            foreach (is_array($fields) ? $fields : [] as $f) {
                if (is_string($f) && preg_match('/^report_v(\d+)$/', $f, $m)) {
                    DB::table('report_versions')->where('imaging_case_id', $e->imaging_case_id)->where('version', (int) $m[1])
                        ->whereIn('status', ['final', 'amended'])->whereNull('no_followup_confirmed_at')
                        ->update(['no_followup_confirmed_at' => $e->created_at, 'no_followup_confirmed_by' => $e->actor_id]);
                }
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('report_versions', 'no_followup_confirmed_at')) {
            Schema::table('report_versions', function (Blueprint $table) {
                $table->dropConstrainedForeignId('no_followup_confirmed_by');
                $table->dropColumn('no_followup_confirmed_at');
            });
        }
    }
};
