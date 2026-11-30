<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Prompt v2 phases C to E (2026-11-30): the structured report and its review, the requests that go through the
 * approval chain (job order, account closing, delete account), job orders in execution with their stage history,
 * collections recorded against a job order, and archived (soft-deleted) clients.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('client_reports', function (Blueprint $table) {
            $table->string('activity_outcome', 30)->nullable()->after('engagement_type');
            $table->string('waiting_on', 30)->nullable();
            $table->boolean('needs_help')->default(false);
            $table->string('blocker', 500)->nullable();
            $table->json('intel')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
        });

        Schema::create('report_comments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_report_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->text('body');
            $table->timestamp('acknowledged_at')->nullable();
            $table->timestamps();
        });

        Schema::create('sales_requests', function (Blueprint $table) {
            $table->id();
            $table->string('type', 20);
            $table->foreignId('opportunity_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('state_corporation_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('government_entity_id')->nullable()->constrained()->nullOnDelete();
            $table->string('status', 30);
            $table->unsignedInteger('version')->default(1);
            $table->json('data');
            $table->foreignId('submitted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'type']);
        });

        Schema::create('approval_steps', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sales_request_id')->constrained()->cascadeOnDelete();
            $table->string('level', 20);
            $table->string('action', 20);
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->text('comment')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('job_orders', function (Blueprint $table) {
            $table->id();
            $table->string('number', 30)->unique();
            $table->foreignId('sales_request_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('opportunity_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('state_corporation_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('government_entity_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedTinyInteger('lot');
            $table->foreignId('rm_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('execution_manager_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('stage', 30);
            $table->string('status', 20)->default('in_progress');
            $table->json('items')->nullable();
            $table->boolean('hazardous')->default(false);
            $table->decimal('quantity', 12, 2)->nullable();
            $table->string('unit', 20)->nullable();
            $table->string('frequency', 100)->nullable();
            $table->string('location')->nullable();
            $table->string('site_contact')->nullable();
            $table->unsignedBigInteger('value_minor')->default(0);
            $table->string('pricing_basis')->nullable();
            $table->string('payment_terms')->nullable();
            $table->string('reference', 150)->nullable();
            $table->date('reference_date')->nullable();
            $table->date('start_date')->nullable();
            $table->text('special_requirements')->nullable();
            $table->unsignedInteger('planned_collections')->nullable();
            $table->foreignId('lso_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('service_order_id')->nullable()->constrained()->nullOnDelete();
            $table->string('status_reason', 1000)->nullable();
            $table->boolean('legacy')->default(false);
            $table->timestamp('assigned_at')->nullable();
            $table->timestamp('stage_changed_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'stage']);
        });

        Schema::create('job_order_stage_histories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('job_order_id')->constrained()->cascadeOnDelete();
            $table->string('from_stage', 30)->nullable();
            $table->string('to_stage', 30);
            $table->string('from_status', 20)->nullable();
            $table->string('to_status', 20);
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('note', 2000)->nullable();
            $table->string('document_path')->nullable();
            $table->string('document_original_filename')->nullable();
            $table->timestamp('created_at')->nullable();
        });

        Schema::table('collections', function (Blueprint $table) {
            $table->foreignId('job_order_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
        });

        Schema::table('state_corporations', fn (Blueprint $table) => $table->softDeletes());
        Schema::table('government_entities', fn (Blueprint $table) => $table->softDeletes());

        foreach ([
            'sales_requests_type' => ['sales_requests', "type IN ('job_order', 'closing', 'delete')"],
            'sales_requests_status' => ['sales_requests', "status IN ('draft', 'submitted', 'supervisor_approved', 'returned', 'rejected', 'approved', 'withdrawn')"],
            'approval_steps_action' => ['approval_steps', "action IN ('submit', 'approve', 'return', 'reject', 'withdraw')"],
            'job_orders_lot' => ['job_orders', 'lot IN (1, 2)'],
            'job_orders_status' => ['job_orders', "status IN ('in_progress', 'on_hold', 'cancelled', 'returned_to_sales', 'completed')"],
        ] as $name => [$table, $condition]) {
            DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$name} CHECK ({$condition})");
        }
    }

    public function down(): void
    {
        Schema::table('government_entities', fn (Blueprint $table) => $table->dropSoftDeletes());
        Schema::table('state_corporations', fn (Blueprint $table) => $table->dropSoftDeletes());
        Schema::table('collections', function (Blueprint $table) {
            $table->dropConstrainedForeignId('recorded_by');
            $table->dropConstrainedForeignId('job_order_id');
        });
        Schema::dropIfExists('job_order_stage_histories');
        Schema::dropIfExists('job_orders');
        Schema::dropIfExists('approval_steps');
        Schema::dropIfExists('sales_requests');
        Schema::dropIfExists('report_comments');
        Schema::table('client_reports', function (Blueprint $table) {
            $table->dropConstrainedForeignId('reviewed_by');
            $table->dropColumn(['activity_outcome', 'waiting_on', 'needs_help', 'blocker', 'intel', 'reviewed_at']);
        });
    }
};
