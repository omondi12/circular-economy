<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The Sales Admin fills every job order and uploads its LSO (2026-12-07, the boss); RMs no longer do.
 *
 * - job_order_asks: an RM asks the Sales Admin for a job order for one of their clients, with a note and files.
 * - sales_requests.rm_id: the client's RM a request counts for (its figures and commission), now that the Sales Admin
 *   (submitted_by) fills job orders for them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('job_order_asks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('state_corporation_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('government_entity_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('opportunity_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedTinyInteger('lot');
            $table->foreignId('rm_id')->constrained('users');
            $table->text('note');
            $table->json('attachments')->nullable(); // no DB default: MySQL rejects defaults on JSON columns
            $table->string('status', 20)->default('open');
            $table->foreignId('sales_request_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('handled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('handled_at')->nullable();
            $table->text('decline_reason')->nullable();
            $table->timestamps();
            $table->index(['status', 'created_at']);
        });
        DB::statement("ALTER TABLE job_order_asks ADD CONSTRAINT job_order_asks_status CHECK (status IN ('open', 'filled', 'declined'))");
        DB::statement('ALTER TABLE job_order_asks ADD CONSTRAINT job_order_asks_lot CHECK (lot IN (1, 2))');

        Schema::table('sales_requests', function (Blueprint $table) {
            $table->foreignId('rm_id')->nullable()->after('submitted_by')->constrained('users')->nullOnDelete();
        });
        DB::table('sales_requests')->update(['rm_id' => DB::raw('submitted_by')]);
    }

    public function down(): void
    {
        Schema::table('sales_requests', function (Blueprint $table) {
            $table->dropConstrainedForeignId('rm_id');
        });
        Schema::dropIfExists('job_order_asks');
    }
};
