<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Monotonic order revisions (additive). Every material change of a linked order (modality, region, laterality, contrast
 * type, clinical indication, cancellation) increments material_revision and records the case version at which it
 * happened. A reconciliation stores the revision it reviewed. Readiness compares revisions and versions — never only
 * content equality or timestamps — so a value that returns to its previous content does not restore an invalidated
 * approval, and a consent recorded in the same second as a change is still recognized as older.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('imaging_orders', function (Blueprint $table) {
            $table->unsignedInteger('material_revision')->default(0);
            $table->unsignedInteger('reconciled_revision')->default(0);
            $table->unsignedInteger('material_case_version')->nullable();
        });
        // A review pending at migration time stays pending.
        DB::table('imaging_orders')->where('case_review_required', true)->update(['material_revision' => 1]);
    }

    public function down(): void
    {
        Schema::table('imaging_orders', function (Blueprint $table) {
            $table->dropColumn(['material_revision', 'reconciled_revision', 'material_case_version']);
        });
    }
};
