<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * MRI Safety Navigator (Sprint 5, additive). One row per version of an implant/device record on a case
 * (append-only: an edit supersedes the previous row, so a verification never survives a later change).
 * No classification is ever computed: recorded_status is what an authorized professional transcribed from the
 * official labeling; UNVERIFIED until then.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mri_implants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('imaging_case_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('record_no'); // stable number of the implant within the case (versions share it)
            $table->unsignedInteger('revision')->default(1);
            $table->foreignId('supersedes_id')->nullable()->constrained('mri_implants')->nullOnDelete();
            $table->string('status', 12)->default('active'); // active | superseded | removed
            $table->string('category', 32)->default('unknown');
            $table->text('patient_description')->nullable();
            $table->string('manufacturer')->nullable();
            $table->string('model')->nullable();
            $table->string('catalog_ref')->nullable();
            $table->text('components')->nullable();
            $table->string('body_location')->nullable();
            $table->string('implanted_on', 32)->nullable();
            $table->string('match_type', 12)->default('none'); // exact | generic | none
            $table->string('recorded_status', 16)->default('UNVERIFIED'); // MR_SAFE | MR_CONDITIONAL | MR_UNSAFE | UNVERIFIED
            $table->text('conditions')->nullable(); // as transcribed from the official labeling
            $table->text('local_scanner')->nullable(); // local equipment the conditions were checked against
            $table->json('documentation')->nullable(); // [{title, url?, kind, accessedOn}]
            $table->boolean('conflict')->default(false);
            $table->text('conflict_note')->nullable();
            $table->string('source', 24)->default('staff_documented'); // patient_reported | staff_documented
            $table->string('verification', 12)->default('UNVERIFIED'); // UNVERIFIED | VERIFIED
            $table->foreignId('verified_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('verified_at')->nullable();
            $table->text('verification_note')->nullable();
            $table->foreignId('author_id')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedInteger('case_version');
            $table->timestamps();
            $table->index(['imaging_case_id', 'status']);
        });

        Schema::table('escalations', function (Blueprint $table) {
            $table->string('kind', 24)->default('clinical'); // clinical | mr_safety
        });
    }

    public function down(): void
    {
        Schema::table('escalations', fn (Blueprint $t) => $t->dropColumn('kind'));
        Schema::dropIfExists('mri_implants');
    }
};
