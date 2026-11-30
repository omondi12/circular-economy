<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Reports on every client (2026-11-30): a ministry, state department or institution can now be reported on like a
 * state corporation, so a report points at one of the two.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('client_reports', function (Blueprint $table) {
            $table->unsignedBigInteger('state_corporation_id')->nullable()->change();
            $table->foreignId('government_entity_id')->nullable()->after('state_corporation_id')->constrained()->cascadeOnDelete();
            $table->index(['government_entity_id', 'report_date']);
        });
    }

    public function down(): void
    {
        DB::table('client_reports')->whereNull('state_corporation_id')->delete();
        Schema::table('client_reports', function (Blueprint $table) {
            $table->dropIndex(['government_entity_id', 'report_date']);
            $table->dropConstrainedForeignId('government_entity_id');
            $table->unsignedBigInteger('state_corporation_id')->nullable(false)->change();
        });
    }
};
