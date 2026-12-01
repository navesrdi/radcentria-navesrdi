<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Knowledge Hub (Sprint 5, additive): reference metadata on the curated catalog (category, modality, language,
 * storage mode, usage restrictions, edition note) and the MRI / gadolinium reference sources. External specialized
 * sources are link-only (never stored, indexed or scraped). Existing rows are only annotated, never altered otherwise.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('evidence_sources', function (Blueprint $table) {
            $table->string('category', 24)->nullable();     // guideline | regulatory | manufacturer | literature | institutional | patient_education | specialized
            $table->string('modality', 8)->nullable();      // CT | MR | US | XR | null (any)
            $table->string('language', 8)->default('en');
            $table->string('storage_mode', 24)->default('authorized_summary'); // authorized_summary | external_link_only
            $table->text('usage_restrictions')->nullable();
            $table->text('edition_note')->nullable();
        });

        foreach (['acr-contrast-allergic-like', 'acr-contrast-premedication', 'acr-contrast-pc-aki', 'acr-contrast-metformin', 'acr-contrast-pregnancy'] as $id) {
            DB::table('evidence_sources')->where('id', $id)->update(['category' => 'guideline', 'modality' => 'CT']);
        }
        DB::table('evidence_sources')->where('id', 'niddk-egfr-adults')->update(['category' => 'guideline']);
        DB::table('evidence_sources')->whereIn('id', ['radiologyinfo-contrast', 'radiologyinfo-ct-abdomen'])->update(['category' => 'patient_education']);

        $now = now();
        foreach (json_decode(file_get_contents(database_path('seeders/data/knowledge-sprint5.json')), true, flags: JSON_THROW_ON_ERROR) as $c) {
            DB::table('evidence_sources')->insertOrIgnore($c + ['accessed_on' => '2026-12-01', 'status' => 'DRAFT', 'reviewer' => null, 'url_status' => 'ok', 'created_at' => $now, 'updated_at' => $now]);
        }
    }

    public function down(): void
    {
        $ids = array_column(json_decode(file_get_contents(database_path('seeders/data/knowledge-sprint5.json')), true), 'id');
        DB::table('evidence_sources')->whereIn('id', $ids)->delete();
        Schema::table('evidence_sources', fn (Blueprint $t) => $t->dropColumn(['category', 'modality', 'language', 'storage_mode', 'usage_restrictions', 'edition_note']));
    }
};
