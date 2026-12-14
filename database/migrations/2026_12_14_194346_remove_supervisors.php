<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Supervisors are removed for good (2026-12-14, the boss's call). Every supervisor account becomes an RM account,
 * active or not as it was, so the clients assigned to them and their history stay; the Head of Sales does what the
 * supervisors did (as the acting supervisor has since 2026-12-07). The teams, the supervisors' counties and the
 * acting-supervisor switch go. A request waiting for the Head of Sales is now 'with_head_of_sales'.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function () {
            foreach (DB::table('users')->where('role', 'supervisor')->get(['id', 'name', 'is_active']) as $supervisor) {
                DB::table('users')->where('id', $supervisor->id)->update(['role' => 'rm', 'updated_at' => now()]);
                DB::table('audit_logs')->insert([
                    'user_id' => null,
                    'action' => 'user.supervisor_role_removed',
                    'subject_type' => 'App\\Models\\User',
                    'subject_id' => $supervisor->id,
                    'meta' => json_encode(['name' => $supervisor->name, 'now' => 'rm', 'active' => (bool) $supervisor->is_active]),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        });

        DB::statement('ALTER TABLE sales_requests DROP CONSTRAINT sales_requests_status');
        DB::table('sales_requests')->whereIn('status', ['submitted', 'supervisor_approved'])->update(['status' => 'with_head_of_sales']);
        DB::statement("ALTER TABLE sales_requests ADD CONSTRAINT sales_requests_status CHECK (status IN ('draft', 'with_sales_admin', 'with_head_of_sales', 'returned', 'rejected', 'approved', 'withdrawn'))");

        Schema::dropIfExists('supervisor_counties');
        Schema::table('users', function (Blueprint $table) {
            $table->dropConstrainedForeignId('supervisor_id');
            $table->dropColumn('acting_supervisor');
        });
    }

    /**
     * The columns and the statuses come back; who was a supervisor is in the audit log.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->foreignId('supervisor_id')->nullable()->after('role')->constrained('users')->nullOnDelete();
            $table->boolean('acting_supervisor')->default(false)->after('supervisor_id');
        });
        Schema::create('supervisor_counties', function (Blueprint $table) {
            $table->id();
            $table->foreignId('supervisor_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('state_corporation_id')->unique()->constrained('state_corporations')->cascadeOnDelete();
            $table->timestamps();
        });

        DB::statement('ALTER TABLE sales_requests DROP CONSTRAINT sales_requests_status');
        DB::table('sales_requests')->where('status', 'with_head_of_sales')->update(['status' => 'supervisor_approved']);
        DB::statement("ALTER TABLE sales_requests ADD CONSTRAINT sales_requests_status CHECK (status IN ('draft', 'submitted', 'with_sales_admin', 'supervisor_approved', 'returned', 'rejected', 'approved', 'withdrawn'))");
    }
};
