<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('patients', function (Blueprint $table) {
            $table->id();
            $table->foreignId('institution_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('mrn');
            $table->string('name');
            $table->date('birth_date');
            $table->string('sex', 1); // F | M (needed for CKD-EPI 2021)
            $table->string('external_source')->nullable(); // e.g. "siim_fhir"
            $table->string('external_id')->nullable();
            $table->boolean('is_synthetic')->default(true);
            $table->timestamps();
            $table->unique(['institution_id', 'mrn']);
        });

        Schema::create('protocols', function (Blueprint $table) {
            $table->id();
            $table->foreignId('institution_id')->constrained()->cascadeOnDelete();
            $table->string('code');
            $table->string('name');
            $table->string('modality', 8);
            $table->string('body_region');
            $table->string('contrast'); // none | iv_iodinated
            $table->text('indications');
            $table->text('notes')->nullable();
            $table->string('status')->default('APPROVED'); // APPROVED | RETIRED
            $table->boolean('standing_eligible')->default(true);
            $table->boolean('is_synthetic')->default(true);
            $table->timestamps();
            $table->unique(['institution_id', 'code']);
        });

        Schema::create('imaging_cases', function (Blueprint $table) {
            $table->id();
            $table->foreignId('institution_id')->constrained()->cascadeOnDelete();
            $table->foreignId('patient_id')->constrained()->cascadeOnDelete();
            $table->string('reference')->unique();
            $table->string('exam_code');
            $table->string('exam_name');
            $table->string('modality', 8);
            $table->string('contrast'); // none | iv_iodinated
            $table->text('clinical_indication')->nullable();
            $table->dateTime('scheduled_at')->nullable();
            $table->string('state')->index();
            $table->unsignedInteger('version')->default(1);
            $table->string('preset');
            $table->foreignId('protocol_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('assigned_nurse_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('assigned_technologist_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('assigned_radiologist_id')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('intake_submitted_at')->nullable();
            $table->boolean('is_sandbox')->default(false);
            $table->string('scenario')->nullable(); // hero | routine | sandbox | fhir
            $table->timestamps();
        });

        Schema::create('case_facts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('imaging_case_id')->constrained()->cascadeOnDelete();
            $table->string('key')->index();
            $table->text('value')->nullable();
            $table->string('unit')->nullable();
            $table->date('observed_on')->nullable();
            $table->string('source_type'); // patient_reported | staff_confirmed | imported | calculated
            $table->string('source_detail')->nullable();
            $table->foreignId('author_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('supersedes_id')->nullable()->constrained('case_facts')->nullOnDelete();
            $table->string('status')->default('active'); // active | draft (agent proposal awaiting human)
            $table->text('note')->nullable();
            $table->unsignedInteger('case_version');
            $table->timestamp('created_at')->useCurrent();
        });

        Schema::create('screening_results', function (Blueprint $table) {
            $table->id();
            $table->foreignId('imaging_case_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('case_version');
            $table->string('ruleset_id');
            $table->string('ruleset_version');
            $table->string('ruleset_status');
            $table->string('status');
            $table->json('findings');
            $table->json('egfr')->nullable();
            $table->timestamp('created_at')->useCurrent();
        });

        Schema::create('escalations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('imaging_case_id')->constrained()->cascadeOnDelete();
            $table->foreignId('created_by')->constrained('users');
            $table->string('assignee_role')->default('radiologist');
            $table->foreignId('assigned_to')->nullable()->constrained('users')->nullOnDelete();
            $table->text('reason');
            $table->text('question');
            $table->json('snapshot');
            $table->foreignId('agent_run_id')->nullable();
            $table->string('status')->default('OPEN'); // OPEN | ANSWERED | CANCELED
            $table->unsignedInteger('case_version');
            $table->timestamps();
        });

        Schema::create('clinician_decisions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('imaging_case_id')->constrained()->cascadeOnDelete();
            $table->foreignId('escalation_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedInteger('case_version');
            $table->string('decision'); // approve | modify_protocol | request_information | decline | assign_protocol
            $table->text('rationale');
            $table->foreignId('protocol_id')->nullable()->constrained()->nullOnDelete();
            $table->json('evidence_ids')->nullable();
            $table->foreignId('reviewer_id')->constrained('users');
            $table->boolean('is_stale')->default(false);
            $table->string('stale_reason')->nullable();
            $table->timestamp('stale_at')->nullable();
            $table->timestamp('created_at')->useCurrent();
        });

        Schema::create('qr_tokens', function (Blueprint $table) {
            $table->id();
            $table->foreignId('imaging_case_id')->constrained()->cascadeOnDelete();
            $table->foreignId('institution_id')->constrained()->cascadeOnDelete();
            $table->string('token_hash', 64)->unique();
            $table->string('code_hash', 64)->unique();
            $table->string('purpose')->default('intake_handoff');
            $table->timestamp('expires_at');
            $table->timestamp('revoked_at')->nullable();
            $table->timestamp('redeemed_at')->nullable();
            $table->foreignId('redeemed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('agent_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('imaging_case_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('role');
            $table->string('channel'); // patient | technologist | nurse | radiologist | escalation_draft
            $table->string('mode'); // live | offline
            $table->string('status'); // running | completed | failed
            $table->unsignedTinyInteger('steps')->default(0);
            $table->string('model')->nullable();
            $table->unsignedInteger('input_tokens')->default(0);
            $table->unsignedInteger('output_tokens')->default(0);
            $table->json('trace')->nullable();
            $table->json('final')->nullable();
            $table->string('error')->nullable();
            $table->timestamps();
        });

        Schema::create('agent_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('agent_run_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('seq');
            $table->string('role'); // user | assistant
            $table->json('content');
            $table->timestamp('created_at')->useCurrent();
        });

        Schema::create('case_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('imaging_case_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('channel'); // patient | technologist | nurse | radiologist
            $table->string('author'); // user | agent
            $table->text('body');
            $table->json('payload')->nullable();
            $table->foreignId('agent_run_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();
        });

        Schema::create('evidence_sources', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('title');
            $table->string('organization');
            $table->string('version_label');
            $table->string('url');
            $table->string('section');
            $table->string('scope');
            $table->string('audience')->default('professional'); // professional | patient
            $table->date('accessed_on');
            $table->string('status')->default('DRAFT'); // DRAFT | REVIEWED
            $table->string('reviewer')->nullable();
            $table->text('summary');
            $table->text('limitations');
            $table->string('url_status')->default('unchecked'); // ok | missing | unchecked
            $table->timestamps();
        });

        Schema::create('audit_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('institution_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('imaging_case_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('actor_role')->nullable();
            $table->string('event_type')->index();
            $table->json('changed_fields')->nullable();
            $table->string('from_state')->nullable();
            $table->string('to_state')->nullable();
            $table->unsignedInteger('case_version')->nullable();
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        foreach (['audit_events', 'evidence_sources', 'case_messages', 'agent_messages', 'agent_runs', 'qr_tokens',
            'clinician_decisions', 'escalations', 'screening_results', 'case_facts', 'imaging_cases', 'protocols', 'patients'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
