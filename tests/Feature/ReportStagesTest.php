<?php

namespace Tests\Feature;

use App\Models\ClientReport;
use App\Models\StateCorporation;
use App\Models\User;
use App\Services\ReportAnalysis;
use App\Support\ClientReportOptions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Stages 13 and 14 renamed (2026-11-27): "Proceed or not" and "Negotiation completed".
 */
class ReportStagesTest extends TestCase
{
    use RefreshDatabase;

    public function test_stages_13_and_14_are_renamed_and_old_reports_move_with_them(): void
    {
        $this->assertCount(14, ClientReportOptions::STAGES);
        $this->assertSame(['Proceed or not', 'Negotiation completed'], array_slice(ClientReportOptions::STAGES, 12));
        $this->assertNotContains('No current opportunity', ClientReportOptions::STAGES);
        $this->assertSame(['Not interested', 'Proceed or not', 'Negotiation completed'], ReportAnalysis::CLOSED_STAGES);

        $rm = User::factory()->create(['role' => User::ROLE_RM, 'phone_number' => '254700000601']);
        $client = StateCorporation::create(['name' => 'Kenya Power', 'classification' => 'State Corporation', 'phase' => StateCorporation::PHASE_TWO, 'assigned_rm_id' => $rm->id]);
        $report = fn (string $stage) => ClientReport::create(['state_corporation_id' => $client->id, 'rm_id' => $rm->id, 'report_date' => today(), 'engagement_type' => 'Physical visit', 'outcome' => 'Met them', 'current_stage' => $stage]);
        $a = $report('No current opportunity');
        $b = $report('Opportunity completed/closed');
        $c = $report('Meeting held');

        (require database_path('migrations/2026_11_27_114239_rename_two_client_report_stages.php'))->up();

        $this->assertSame('Proceed or not', $a->fresh()->current_stage);
        $this->assertSame('Negotiation completed', $b->fresh()->current_stage);
        $this->assertSame('Meeting held', $c->fresh()->current_stage);
    }
}
