<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Acting supervisor (2026-12-07, the boss): with every supervisor deactivated until new ones are appointed, the Head of
 * Sales (Kenneth Wambu) does all supervisors' work for every RM. An admin turns it on and off in Team Accounts.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('acting_supervisor')->default(false)->after('supervisor_id');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('acting_supervisor');
        });
    }
};
