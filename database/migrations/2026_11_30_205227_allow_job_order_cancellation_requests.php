<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Cancelling a job order goes through the approval chain (2026-11-30, the boss): a new request type.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE sales_requests DROP CONSTRAINT sales_requests_type');
        DB::statement("ALTER TABLE sales_requests ADD CONSTRAINT sales_requests_type CHECK (type IN ('job_order', 'closing', 'delete', 'job_order_cancel'))");
    }

    public function down(): void
    {
        DB::table('sales_requests')->where('type', 'job_order_cancel')->delete();
        DB::statement('ALTER TABLE sales_requests DROP CONSTRAINT sales_requests_type');
        DB::statement("ALTER TABLE sales_requests ADD CONSTRAINT sales_requests_type CHECK (type IN ('job_order', 'closing', 'delete'))");
    }
};
