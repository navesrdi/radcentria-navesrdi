<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Clinical integrity (sprint Block 2). Additive only: new nullable/defaulted columns and one new table.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Explicit urgent alerts (patient "I have symptoms now", chat safety rule, staff). Resolved only by authorized staff.
        Schema::create('urgent_alerts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('imaging_case_id')->constrained()->cascadeOnDelete();
            $table->foreignId('raised_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('source'); // patient_button | chat_safety_rule | assistant | staff
            $table->text('note')->nullable();
            $table->string('status')->default('OPEN'); // OPEN | RESOLVED
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('resolution')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();
            $table->index(['imaging_case_id', 'status']);
        });

        // The order's anatomical region, for protocol compatibility checks.
        Schema::table('imaging_cases', function (Blueprint $table) {
            $table->string('body_region')->nullable();
        });
        DB::table('imaging_cases')->where('exam_code', 'like', 'CT-AP%')->update(['body_region' => 'Abdomen/Pelvis']);
        DB::table('imaging_cases')->where('exam_code', 'like', 'CT-HEAD%')->update(['body_region' => 'Head']);

        // Lab values as entered (before unit conversion), so corrections keep the original unit.
        Schema::table('case_facts', function (Blueprint $table) {
            $table->string('entered_value')->nullable();
            $table->string('entered_unit')->nullable();
        });

        // Birth date precision (FHIR allows YYYY or YYYY-MM) and administrative gender kept apart from clinical sex.
        Schema::table('patients', function (Blueprint $table) {
            $table->string('birth_date_precision', 8)->default('day'); // day | month | year
            $table->string('birth_date_raw', 10)->nullable();
            $table->string('administrative_gender', 16)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('patients', function (Blueprint $table) {
            $table->dropColumn(['birth_date_precision', 'birth_date_raw', 'administrative_gender']);
        });
        Schema::table('case_facts', function (Blueprint $table) {
            $table->dropColumn(['entered_value', 'entered_unit']);
        });
        Schema::table('imaging_cases', function (Blueprint $table) {
            $table->dropColumn('body_region');
        });
        Schema::dropIfExists('urgent_alerts');
    }
};
