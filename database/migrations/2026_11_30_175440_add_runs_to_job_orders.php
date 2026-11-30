<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Recurring job orders (2026-11-30, Prompt v2 section 8): each repeat is a run under the first job order, numbered.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('job_orders', function (Blueprint $table) {
            $table->foreignId('parent_id')->nullable()->after('number')->constrained('job_orders')->nullOnDelete();
            $table->unsignedInteger('run')->default(1)->after('parent_id');
        });
    }

    public function down(): void
    {
        Schema::table('job_orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('parent_id');
            $table->dropColumn('run');
        });
    }
};
