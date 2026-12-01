<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * AfterSign Lite (sprint Block 4): report versions on the same imaging case, and actionable follow-up items
 * with a closed-loop communication lifecycle. New tables only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('report_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('imaging_case_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('version');
            $table->string('status'); // preliminary | final | amended
            $table->text('body');
            $table->text('amendment_reason')->nullable();
            $table->foreignId('author_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('supersedes_id')->nullable()->constrained('report_versions')->nullOnDelete();
            $table->timestamp('signed_at')->nullable();
            $table->timestamp('released_at')->nullable(); // released to the patient portal (per release policy)
            $table->foreignId('released_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('extraction_status')->nullable(); // null | extracted | none_found | failed
            $table->string('extraction_origin')->nullable(); // ai | offline_rules
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['imaging_case_id', 'version']);
        });

        Schema::create('followup_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('imaging_case_id')->constrained()->cascadeOnDelete();
            $table->foreignId('report_version_id')->constrained()->cascadeOnDelete();
            $table->string('kind'); // follow_up_imaging | clinical_evaluation | actionable_finding | amendment
            $table->text('excerpt'); // exact supporting text from the report
            $table->text('recommendation'); // communication content (draft until approved)
            $table->text('patient_message')->nullable(); // plain-language text, approved by a clinician
            $table->string('recipient')->default('referring_physician'); // referring_physician | patient | both
            $table->string('due_interval')->nullable(); // only when explicitly stated in the report
            $table->date('due_date')->nullable();
            $table->string('responsible_role')->nullable(); // who owns the follow-up
            $table->string('origin'); // ai | offline_rules | manual
            $table->string('ai_status'); // extracted | needs_clarification | not_applicable
            $table->string('status')->default('AWAITING_REVIEW');
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->foreignId('communicated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('communicated_at')->nullable();
            $table->timestamp('physician_ack_at')->nullable();
            $table->foreignId('physician_ack_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('patient_ack_at')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('resolution')->nullable();
            $table->text('review_note')->nullable(); // rejection reason or amendment warning
            $table->boolean('amendment_flag')->default(false); // report amended after this was communicated
            $table->timestamps();
            $table->index(['imaging_case_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('followup_items');
        Schema::dropIfExists('report_versions');
    }
};
