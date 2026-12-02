<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Urgent alert lifecycle (additive): registered → acknowledged → in assessment → referred for physician review →
 * resolved. `status` keeps its meaning (OPEN | RESOLVED) so every existing guard is unchanged; `stage` adds the
 * steps in between. Each step is an append-only event with who, role, when and what was documented.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('urgent_alerts', function (Blueprint $table) {
            $table->string('stage')->default('registered'); // registered | acknowledged | in_assessment | referred | resolved
            $table->string('resolver_role')->nullable();
        });

        Schema::create('urgent_alert_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('urgent_alert_id')->constrained()->cascadeOnDelete();
            $table->foreignId('imaging_case_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('role')->nullable();
            $table->string('kind'); // raised | acknowledged | assessment | referred | resolved
            $table->text('note')->nullable();
            $table->text('action_taken')->nullable();
            $table->unsignedInteger('case_version')->nullable();
            $table->timestamps();
            $table->index(['urgent_alert_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('urgent_alert_events');
        Schema::table('urgent_alerts', function (Blueprint $table) {
            $table->dropColumn(['stage', 'resolver_role']);
        });
    }
};
