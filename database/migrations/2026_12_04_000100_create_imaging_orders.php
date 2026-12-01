<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Imaging Order Intelligence (additive). The original requisition is preserved verbatim (raw_text / raw_resource);
 * interpretation, professional verification and protocol proposals are stored beside it, versioned, never over it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('imaging_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('institution_id')->constrained()->cascadeOnDelete();
            $table->string('sandbox_key', 64)->nullable()->index();
            $table->foreignId('imaging_case_id')->nullable()->constrained()->nullOnDelete();
            $table->string('reference', 40)->unique();
            $table->string('source', 20); // structured | free_text | fhir_fixture | fhir_live
            $table->string('fhir_version', 4)->nullable(); // R4 | R5 (never mixed)
            $table->string('scenario', 40)->nullable();
            $table->longText('raw_text')->nullable();
            $table->json('raw_resource')->nullable();
            $table->string('status', 24)->default('received');
            $table->unsignedInteger('version')->default(1);
            $table->json('fields')->nullable();      // field => {value, state, excerpt}
            $table->json('proposal')->nullable();    // Protocol Proposal (DRAFT) bound to the order version
            $table->json('history')->nullable();     // append-only list of {at, by, event, version, note}
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
        // Reference for the neuroradiology scenario (link-only, DRAFT).
        DB::table('evidence_sources')->insertOrIgnore(self::ACR_HEAD + ['accessed_on' => '2026-12-01', 'status' => 'DRAFT', 'url_status' => 'ok', 'created_at' => now(), 'updated_at' => now()]);
    }

    public const ACR_HEAD = [
        'id' => 'acr-mri-accreditation-head', 'title' => 'MRI Exam-Specific Parameters: Head and Neck Module',
        'organization' => 'American College of Radiology (ACR) — Accreditation support', 'version_label' => 'Accreditation support article (accessed 2026-12-01)',
        'url' => 'https://accreditationsupport.acr.org/support/solutions/articles/11000061019-mri-exam-specific-parameters-head-and-neck-module',
        'section' => 'Head and neck module: exam-specific parameters', 'scope' => 'MRI accreditation requirements (not institutional protocols)', 'audience' => 'professional',
        'summary' => 'ACR accreditation guidance on exam-specific MRI parameters for the head and neck module. It does not replace institutional protocols, appropriateness criteria or individual clinical review.',
        'limitations' => 'Accreditation reference only; link-only, not reproduced. DRAFT, not clinically reviewed for this use.',
        'category' => 'guideline', 'modality' => 'MR', 'language' => 'en', 'storage_mode' => 'external_link_only',
        'usage_restrictions' => 'ACR content: consult on the ACR website.', 'edition_note' => 'Check the current article version.',
    ];

    public function down(): void
    {
        DB::table('evidence_sources')->where('id', 'acr-mri-accreditation-head')->delete();
        Schema::dropIfExists('imaging_orders');
    }
};
