<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Report stages become a pipeline per lot (2026-11-27, the boss): the lot, the main stage (negotiation, contracting,
 * …) with current_stage as its sub-stage, and a document for the stages that take one (auction list, invoice). Every
 * report so far is at a negotiation sub-stage.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('client_reports', function (Blueprint $table) {
            $table->unsignedTinyInteger('lot')->nullable()->after('outcome');
            $table->string('stage', 40)->nullable()->after('lot');
            $table->string('document_path')->nullable()->after('comments');
            $table->string('document_original_filename')->nullable()->after('document_path');
        });

        DB::table('client_reports')->whereNull('stage')->update(['stage' => 'negotiation']);
    }

    public function down(): void
    {
        Schema::table('client_reports', function (Blueprint $table) {
            $table->dropColumn(['lot', 'stage', 'document_path', 'document_original_filename']);
        });
    }
};
