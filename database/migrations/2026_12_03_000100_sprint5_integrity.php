<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Sprint 5.0 (additive only; existing rows untouched except the explicit legacy quarantine flag below).
 *  - imaging_cases: workflow policy pinned per case (snapshot + version) and a quarantine flag for legacy rows.
 *  - clinician_decisions: which findings were reviewed, against which facts and policy version.
 *  - agent_runs: language, rule-set and policy versions pinned per run.
 *  - ai_call_reservations: atomic AI budget (global / sandbox / user) with idempotency keys.
 *  - care_tasks: post-exam tasks (e.g. symptoms reported after the case was closed), resolved by staff.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('imaging_cases', function (Blueprint $table) {
            $table->json('policy_snapshot')->nullable();
            $table->unsignedInteger('policy_version')->default(0);
            $table->timestamp('quarantined_at')->nullable();
            $table->string('quarantine_reason')->nullable();
        });

        Schema::table('clinician_decisions', function (Blueprint $table) {
            $table->json('reviewed_findings')->nullable();
            $table->string('facts_fingerprint', 64)->nullable();
            $table->unsignedInteger('policy_version')->nullable();
        });

        Schema::table('agent_runs', function (Blueprint $table) {
            $table->string('locale', 8)->nullable();
            $table->string('ruleset_version', 64)->nullable();
            $table->unsignedInteger('policy_version')->nullable();
        });

        Schema::create('ai_call_reservations', function (Blueprint $table) {
            $table->id();
            $table->string('idempotency_key', 120)->unique();
            $table->string('period', 8)->index(); // Ymd
            $table->string('sandbox_key', 64)->nullable()->index();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('feature', 24); // marie | aftersign
            $table->string('status', 12)->default('reserved'); // reserved | sent | failed
            $table->timestamps();
        });

        Schema::create('care_tasks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('imaging_case_id')->constrained()->cascadeOnDelete();
            $table->foreignId('institution_id')->constrained()->cascadeOnDelete();
            $table->string('sandbox_key', 64)->nullable()->index();
            $table->string('kind', 40); // post_exam_symptoms
            $table->string('source', 40); // patient_button | chat_safety_rule | assistant
            $table->text('note')->nullable();
            $table->string('assignee_role', 20)->default('nurse');
            $table->foreignId('assigned_to')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 12)->default('OPEN'); // OPEN | RESOLVED
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('resolution')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();
            $table->index(['institution_id', 'status']);
        });

        // Legacy sandbox rows: cases created as sandbox before per-visitor isolation have is_sandbox = 1 but no
        // sandbox_key. They belong to no visitor; quarantine them (hidden everywhere) instead of guessing an owner.
        DB::table('imaging_cases')->where('is_sandbox', true)->whereNull('sandbox_key')
            ->update(['quarantined_at' => now(), 'quarantine_reason' => 'legacy sandbox case without owner (pre-isolation)']);
    }

    public function down(): void
    {
        Schema::dropIfExists('care_tasks');
        Schema::dropIfExists('ai_call_reservations');
        Schema::table('agent_runs', fn (Blueprint $t) => $t->dropColumn(['locale', 'ruleset_version', 'policy_version']));
        Schema::table('clinician_decisions', fn (Blueprint $t) => $t->dropColumn(['reviewed_findings', 'facts_fingerprint', 'policy_version']));
        Schema::table('imaging_cases', fn (Blueprint $t) => $t->dropColumn(['policy_snapshot', 'policy_version', 'quarantined_at', 'quarantine_reason']));
    }
};
