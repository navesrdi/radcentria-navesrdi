<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sandbox isolation: each visitor sandbox gets its own synthetic identities and cases, tagged with
 * an unguessable key. NULL means the fixed, shared demo seed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('sandbox_key', 64)->nullable()->index();
        });
        Schema::table('imaging_cases', function (Blueprint $table) {
            $table->string('sandbox_key', 64)->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('imaging_cases', function (Blueprint $table) {
            $table->dropIndex(['sandbox_key']);
            $table->dropColumn('sandbox_key');
        });
        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex(['sandbox_key']);
            $table->dropColumn('sandbox_key');
        });
    }
};
