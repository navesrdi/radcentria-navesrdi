<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Demo naming (sprint Block 3.1): illustrative workflow examples, not real institutions.
 * Data-only and idempotent; slugs (used internally) are unchanged.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('institutions')->where('slug', 'demo-us')->update(['name' => 'US Medical Center']);
        DB::table('institutions')->where('slug', 'demo-sp')->update(['name' => 'Brazilian Medical Center']);
    }

    public function down(): void
    {
        DB::table('institutions')->where('slug', 'demo-us')->update(['name' => 'Demo Medical Center']);
        DB::table('institutions')->where('slug', 'demo-sp')->update(['name' => 'Demo Hospital São Paulo']);
    }
};
