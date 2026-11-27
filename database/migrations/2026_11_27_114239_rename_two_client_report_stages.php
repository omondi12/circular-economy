<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Two report stages renamed (2026-11-27, the boss): "No current opportunity" is now "Proceed or not" and
 * "Opportunity completed/closed" is now "Negotiation completed". Reports already logged move with them.
 */
return new class extends Migration
{
    private const RENAMED = [
        'No current opportunity' => 'Proceed or not',
        'Opportunity completed/closed' => 'Negotiation completed',
    ];

    public function up(): void
    {
        foreach (self::RENAMED as $old => $new) {
            DB::table('client_reports')->where('current_stage', $old)->update(['current_stage' => $new]);
        }
    }

    public function down(): void
    {
        foreach (self::RENAMED as $old => $new) {
            DB::table('client_reports')->where('current_stage', $new)->update(['current_stage' => $old]);
        }
    }
};
