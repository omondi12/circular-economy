<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The execution plan (2026-12-03, the boss): the Execution Manager plans each job order (start and end dates, who
 * they collaborate with, notes and up to five milestones) and the Head of Operations approves it or returns it. Its
 * dates are the job order's SLA.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('execution_plans', function (Blueprint $table) {
            $table->id();
            $table->foreignId('job_order_id')->unique()->constrained()->cascadeOnDelete();
            $table->date('start_date');
            $table->date('end_date');
            $table->string('collaborators', 500)->nullable();
            $table->text('notes')->nullable();
            $table->jsonb('milestones'); // no DB default: MySQL rejects defaults on JSON columns; the model defaults it to []
            $table->string('status', 20)->default('submitted');
            $table->foreignId('submitted_by')->constrained('users');
            $table->timestamp('submitted_at');
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->text('review_comment')->nullable();
            $table->timestamps();
            $table->index('status');
        });

        DB::statement("ALTER TABLE execution_plans ADD CONSTRAINT execution_plans_status CHECK (status IN ('submitted', 'approved', 'returned'))");
        DB::statement('ALTER TABLE execution_plans ADD CONSTRAINT execution_plans_dates CHECK (end_date >= start_date)');
    }

    public function down(): void
    {
        Schema::dropIfExists('execution_plans');
    }
};
