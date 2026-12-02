<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Order ↔ case reconciliation (additive). A linked order supports a case only while it is active and its clinically
 * relevant content (modality, region, laterality, contrast) is the one that was explicitly reconciled with the case
 * plan. The reconciled content is stored so every dependent transition (safety check, decision acknowledgement,
 * acquisition) can compare it with the CURRENT order, not with a flag. material_changed_at lets an outdated consent
 * be detected. FHIR intent is kept: a proposal or plan never becomes an operational order.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('imaging_orders', function (Blueprint $table) {
            $table->json('reconciled_signature')->nullable();
            $table->unsignedInteger('reconciled_version')->nullable();
            $table->timestamp('reconciled_at')->nullable();
            $table->string('reconciled_by', 120)->nullable();
            $table->timestamp('linked_at')->nullable();
            $table->timestamp('material_changed_at')->nullable();
            $table->string('fhir_intent', 24)->nullable();
        });
        // Existing links: the content that was current at link time was reconciled unless a review is pending.
        foreach (DB::table('imaging_orders')->whereNotNull('imaging_case_id')->get(['id', 'fields', 'version', 'case_review_required', 'updated_at']) as $o) {
            if ($o->case_review_required) {
                continue;
            }
            $f = json_decode((string) $o->fields, true) ?: [];
            $sig = [];
            foreach (['modality', 'body_region', 'laterality', 'contrast_requested'] as $k) {
                $sig[$k] = $f[$k]['value'] ?? (($f[$k]['state'] ?? null) === 'conflicting' ? 'conflicting' : null);
            }
            DB::table('imaging_orders')->where('id', $o->id)->update([
                'reconciled_signature' => json_encode($sig), 'reconciled_version' => $o->version, 'reconciled_at' => $o->updated_at,
                'reconciled_by' => 'link (migrated)', 'linked_at' => $o->updated_at,
            ]);
        }
    }

    public function down(): void
    {
        Schema::table('imaging_orders', function (Blueprint $table) {
            $table->dropColumn(['reconciled_signature', 'reconciled_version', 'reconciled_at', 'reconciled_by', 'linked_at', 'material_changed_at', 'fhir_intent']);
        });
    }
};
