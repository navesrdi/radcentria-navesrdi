<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Sprint 4.0 (additive only):
 * - sandbox_settings: workflow toggles private to one visitor sandbox (the institution settings stay untouched).
 * - audit_events.sandbox_key: so an admin only ever sees audit metadata of their own sandbox (or of the shared seed).
 * - users.locale: language preference for real (non-demo) accounts; demo identities use a per-browser cookie.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sandbox_settings', function (Blueprint $table) {
            $table->id();
            $table->string('sandbox_key', 64);
            $table->foreignId('institution_id')->constrained()->cascadeOnDelete();
            $table->json('settings')->nullable();
            $table->timestamps();
            $table->unique(['sandbox_key', 'institution_id']);
        });

        Schema::table('audit_events', function (Blueprint $table) {
            $table->string('sandbox_key', 64)->nullable()->index();
        });

        Schema::table('users', function (Blueprint $table) {
            $table->string('locale', 10)->nullable();
        });

        // Backfill: case sandbox first, then the actor's sandbox.
        DB::statement('UPDATE audit_events SET sandbox_key = (SELECT sandbox_key FROM imaging_cases WHERE imaging_cases.id = audit_events.imaging_case_id) WHERE imaging_case_id IS NOT NULL');
        DB::statement('UPDATE audit_events SET sandbox_key = (SELECT sandbox_key FROM users WHERE users.id = audit_events.actor_id) WHERE sandbox_key IS NULL AND actor_id IS NOT NULL');
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn('locale'));
        Schema::table('audit_events', function (Blueprint $t) {
            $t->dropIndex(['sandbox_key']);
            $t->dropColumn('sandbox_key');
        });
        Schema::dropIfExists('sandbox_settings');
    }
};
