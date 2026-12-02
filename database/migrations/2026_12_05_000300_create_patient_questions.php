<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "My Questions" (additive): questions the patient leaves for a specific member of the care team. Not a channel for
 * urgent symptoms (the "I have symptoms now" button is). A professional's answer is stored apart from Marie's
 * educational replies, with who answered and when; the patient can mark a question as clarified.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('patient_questions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('imaging_case_id')->constrained()->cascadeOnDelete();
            $table->foreignId('author_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('audience'); // nurse | technologist | radiologist
            $table->text('body');
            $table->string('status')->default('open'); // open | answered | clarified
            $table->text('answer')->nullable();
            $table->foreignId('answered_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('answered_at')->nullable();
            $table->timestamp('clarified_at')->nullable();
            $table->timestamps();
            $table->index(['imaging_case_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('patient_questions');
    }
};
