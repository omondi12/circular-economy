<?php

use App\Support\SalesPipeline;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The sales pipeline (2026-11-30, Prompt v2 phase B): an opportunity per client and lot that owns its stage, with
 * the history of every change, structured contacts and dated next actions. A client is a state corporation or a
 * government entity (ministry, state department, institution), so each row points at exactly one of the two.
 * Reports, LSOs and service orders link to their opportunity. LSOs no longer disappear when their RM's account is
 * deleted.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('opportunities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('state_corporation_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('government_entity_id')->nullable()->constrained()->cascadeOnDelete();
            $table->unsignedTinyInteger('lot')->default(0); // 0 = to be confirmed
            $table->string('stage', 30)->default(SalesPipeline::PROSPECTING);
            $table->string('status', 30)->default(SalesPipeline::ACTIVE);
            $table->string('outcome', 30)->nullable();
            $table->string('go_no_go', 10)->nullable();
            $table->string('outcome_reason', 1000)->nullable();
            $table->date('revisit_date')->nullable();
            $table->unsignedBigInteger('estimated_value_minor')->nullable();
            $table->date('expected_close_date')->nullable();
            $table->timestamp('stage_changed_at')->nullable();
            $table->timestamp('last_activity_at')->nullable();
            $table->timestamp('won_at')->nullable();
            $table->boolean('review_stage')->default(false);
            $table->string('migrated_stage_confidence', 10)->nullable();
            $table->string('legacy_stage', 255)->nullable();
            $table->string('legacy_execution_stage', 40)->nullable();
            $table->timestamps();

            $table->unique(['state_corporation_id', 'lot']);
            $table->unique(['government_entity_id', 'lot']);
            $table->index(['stage', 'outcome']);
        });

        Schema::create('opportunity_stage_histories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('opportunity_id')->constrained()->cascadeOnDelete();
            $table->string('from_stage', 30)->nullable();
            $table->string('to_stage', 30);
            $table->string('from_status', 30)->nullable();
            $table->string('to_status', 30)->nullable();
            $table->string('outcome', 30)->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('source', 20);
            $table->string('note', 2000)->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['opportunity_id', 'created_at']);
        });

        Schema::create('contacts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('state_corporation_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('government_entity_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('role_title')->nullable();
            $table->string('phone', 30)->nullable();
            $table->string('email')->nullable();
            $table->boolean('is_procurement')->default(false);
            $table->boolean('is_decision_maker')->default(false);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('next_actions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('opportunity_id')->constrained()->cascadeOnDelete();
            $table->foreignId('client_report_id')->nullable()->constrained()->nullOnDelete();
            $table->string('type', 20);
            $table->date('due_date');
            $table->foreignId('owner_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 20)->default('open');
            $table->string('note', 500)->nullable();
            $table->timestamp('done_at')->nullable();
            $table->timestamps();

            $table->index(['owner_id', 'status', 'due_date']);
        });

        Schema::table('client_reports', function (Blueprint $table) {
            $table->foreignId('opportunity_id')->nullable()->after('state_corporation_id')->constrained()->nullOnDelete();
            $table->foreignId('contact_id')->nullable()->after('opportunity_id')->constrained()->nullOnDelete();
        });
        Schema::table('lsos', function (Blueprint $table) {
            $table->foreignId('opportunity_id')->nullable()->after('state_corporation_id')->constrained()->nullOnDelete();
        });
        Schema::table('service_orders', function (Blueprint $table) {
            $table->foreignId('opportunity_id')->nullable()->after('customer_name')->constrained()->nullOnDelete();
        });

        // An LSO outlives its RM's account: deleting the user is refused instead of deleting the order
        Schema::table('lsos', function (Blueprint $table) {
            $table->dropForeign(['user_id']);
            $table->foreign('user_id')->references('id')->on('users')->restrictOnDelete();
        });

        $this->checks();
    }

    public function down(): void
    {
        Schema::table('lsos', function (Blueprint $table) {
            $table->dropForeign(['user_id']);
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            $table->dropConstrainedForeignId('opportunity_id');
        });
        Schema::table('service_orders', fn (Blueprint $table) => $table->dropConstrainedForeignId('opportunity_id'));
        Schema::table('client_reports', function (Blueprint $table) {
            $table->dropConstrainedForeignId('contact_id');
            $table->dropConstrainedForeignId('opportunity_id');
        });
        Schema::dropIfExists('next_actions');
        Schema::dropIfExists('contacts');
        Schema::dropIfExists('opportunity_stage_histories');
        Schema::dropIfExists('opportunities');
    }

    /**
     * The fixed values, enforced by the database (MySQL 8.0.16+, MariaDB and Postgres all honour CHECK).
     */
    private function checks(): void
    {
        $in = fn (array $values) => "'".implode("', '", $values)."'";

        foreach ([
            'opportunities_one_client' => ['opportunities', '(state_corporation_id IS NULL) <> (government_entity_id IS NULL)'],
            'opportunities_lot' => ['opportunities', 'lot IN (0, 1, 2)'],
            'opportunities_stage' => ['opportunities', 'stage IN ('.$in(array_keys(SalesPipeline::STAGES)).')'],
            'opportunities_status' => ['opportunities', 'status IN ('.$in(array_keys(SalesPipeline::STATUSES)).')'],
            'opportunities_outcome' => ['opportunities', 'outcome IS NULL OR outcome IN ('.$in(array_keys(SalesPipeline::OUTCOMES)).')'],
            'opportunities_go_no_go' => ['opportunities', "go_no_go IS NULL OR go_no_go IN ('pending', 'go', 'no_go')"],
            'contacts_one_client' => ['contacts', '(state_corporation_id IS NULL) <> (government_entity_id IS NULL)'],
            'next_actions_type' => ['next_actions', 'type IN ('.$in(array_keys(SalesPipeline::ACTION_TYPES)).')'],
            'next_actions_status' => ['next_actions', "status IN ('open', 'done', 'cancelled')"],
        ] as $name => [$table, $condition]) {
            // MySQL refuses a CHECK on a column with an ON DELETE action; the models enforce one client there
            if (str_ends_with($name, '_one_client') && DB::getDriverName() !== 'pgsql') {
                continue;
            }

            DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$name} CHECK ({$condition})");
        }
    }
};
