<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Execution Manager replaces Operations (2026-11-30, the boss): the same accounts keep the same access under the
 * new name. Head of Sales and Head of Operations are new roles and need no data change.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('users')->where('role', 'operations')->update(['role' => 'execution_manager']);
    }

    public function down(): void
    {
        DB::table('users')->where('role', 'execution_manager')->update(['role' => 'operations']);
        DB::table('users')->whereIn('role', ['head_of_sales', 'head_of_operations'])->update(['role' => 'operations']);
    }
};
