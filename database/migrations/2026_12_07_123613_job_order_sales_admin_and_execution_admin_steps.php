<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The job order chain (2026-12-07, the boss): RM → Sales Admin → Head of Sales → Head of Execution (approves) →
 * Execution Admin (assigns the Execution Manager) → Execution Manager. The Head of Execution's approval is now its own
 * step, before the job order is assigned and accepted into execution.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('job_orders', function (Blueprint $table) {
            $table->timestamp('execution_approved_at')->nullable()->after('accepted_by');
            $table->foreignId('execution_approved_by')->nullable()->after('execution_approved_at')->constrained('users')->nullOnDelete();
        });

        // Accepted before this step existed: the Head of Operations approved and assigned it in one go
        DB::table('job_orders')->whereNotNull('accepted_at')->update(['execution_approved_at' => DB::raw('accepted_at'), 'execution_approved_by' => DB::raw('accepted_by')]);

        // A job order now waits for the Sales Admin between the supervisor and the Head of Sales
        DB::statement('ALTER TABLE sales_requests DROP CONSTRAINT sales_requests_status');
        DB::statement("ALTER TABLE sales_requests ADD CONSTRAINT sales_requests_status CHECK (status IN ('draft', 'submitted', 'with_sales_admin', 'supervisor_approved', 'returned', 'rejected', 'approved', 'withdrawn'))");
    }

    public function down(): void
    {
        DB::table('sales_requests')->where('status', 'with_sales_admin')->update(['status' => 'supervisor_approved']);
        DB::statement('ALTER TABLE sales_requests DROP CONSTRAINT sales_requests_status');
        DB::statement("ALTER TABLE sales_requests ADD CONSTRAINT sales_requests_status CHECK (status IN ('draft', 'submitted', 'supervisor_approved', 'returned', 'rejected', 'approved', 'withdrawn'))");

        Schema::table('job_orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('execution_approved_by');
            $table->dropColumn('execution_approved_at');
        });
    }
};
