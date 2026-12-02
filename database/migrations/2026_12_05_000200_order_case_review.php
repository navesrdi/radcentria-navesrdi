<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Order ↔ case integration (additive): when a linked order changes in a clinically relevant way (modality, region,
 * laterality, contrast), the case needs an explicit radiologist review of the change before it can progress.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('imaging_orders', function (Blueprint $table) {
            $table->boolean('case_review_required')->default(false);
            $table->string('case_review_reason')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('imaging_orders', function (Blueprint $table) {
            $table->dropColumn(['case_review_required', 'case_review_reason']);
        });
    }
};
