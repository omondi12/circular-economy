<?php

namespace Tests\Feature;

use App\Models\ClientReport;
use App\Models\StateCorporation;
use App\Models\User;
use App\Services\PipelineBackfill;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The stage pipeline (2026-11-29) moved off the execution page to the sales dashboard (2026-11-30): every client's
 * opportunity per lot and stage, mapped from its reports, with drill-down by supervisor and RM.
 */
class ExecutionStagePipelineTest extends TestCase
{
    use RefreshDatabase;

    private User $allan;

    private User $kadir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-11-29 10:00');
        config(['services.public_dashboard.key' => 'boss-key']);

        $this->allan = User::factory()->create(['role' => User::ROLE_SUPERVISOR, 'name' => 'Allan Sifuna', 'phone_number' => '254700000801']);
        $this->kadir = User::factory()->create(['role' => User::ROLE_SUPERVISOR, 'name' => 'Kadir Miriam', 'phone_number' => '254700000802']);
        $grace = User::factory()->create(['role' => User::ROLE_RM, 'name' => 'Grace Wambui', 'phone_number' => '254700000803', 'supervisor_id' => $this->allan->id]);
        $zamar = User::factory()->create(['role' => User::ROLE_RM, 'name' => 'Zamar Muthoni', 'phone_number' => '254700000804', 'supervisor_id' => $this->kadir->id]);

        $client = fn (string $name, User $rm) => StateCorporation::create(['name' => $name, 'classification' => 'State Corporation', 'phase' => StateCorporation::PHASE_TWO, 'assigned_rm_id' => $rm->id]);
        $report = fn (StateCorporation $c, User $rm, string $on, ?int $lot, ?string $stage, string $sub, array $extra = []) => ClientReport::create([
            'state_corporation_id' => $c->id, 'rm_id' => $rm->id, 'created_by' => $rm->id, 'report_date' => $on, 'engagement_type' => 'Physical visit',
            'outcome' => 'Met procurement', 'lot' => $lot, 'stage' => $stage, 'current_stage' => $sub, ...$extra,
        ]);

        $kplc = $client('Kenya Power', $grace);
        $report($kplc, $grace, '2026-11-20', null, 'negotiation', 'Meeting held');
        $report($kplc, $grace, '2026-11-27', 1, 'auction', 'Auction date set', ['document_path' => 'report-documents/x.xlsx', 'document_original_filename' => 'bidders.xlsx', 'next_action' => 'Register bidders']);
        $report($client('KenGen', $grace), $grace, '2026-11-28', 1, 'contracting', 'Contract awarded');
        $report($client('Kenya Ports Authority', $zamar), $zamar, '2026-11-26', 2, 'collection', 'Collection done');
        $report($client('Kenya Railways', $zamar), $zamar, '2026-11-10', null, 'negotiation', 'Awaiting response');
    }

    public function test_the_pipeline_is_on_the_sales_dashboard_not_the_execution_page(): void
    {
        app(PipelineBackfill::class)->run();

        $this->get('/lso-execution?key=boss-key')->assertOk()->assertDontSee('Stage pipeline')->assertDontSee('Certificate of sale issued');

        $response = $this->get('/sales-dashboard?key=boss-key')->assertOk()
            ->assertSee('Sales dashboard')->assertSee('Pipeline by lot and stage')->assertSee('Allan Sifuna')->assertSee('Kadir Miriam');

        $pipeline = $response->viewData('pipeline');
        // Kenya Power reported at auction and KenGen's "Contract awarded" (Lot 1); Kenya Ports Authority at collection (Lot 2)
        $this->assertSame(1, $pipeline[1]['contracting']['count']);
        $this->assertSame(2, $response->viewData('outcomes')['won']);
        // Kenya Railways was last "Awaiting response" with no lot: Prospecting, waiting on the client
        $this->assertSame(1, $pipeline[0]['prospecting']['count']);
        $this->assertSame(1, $response->viewData('waiting')['waiting_client']);
    }

    public function test_the_supervisor_and_lot_filters_narrow_the_pipeline(): void
    {
        app(PipelineBackfill::class)->run();

        $all = $this->get('/sales-dashboard?key=boss-key')->assertOk()->viewData('headline')['open'];
        $kadir = $this->get('/sales-dashboard?supervisor_id='.$this->kadir->id)->assertOk()->viewData('headline')['open'];
        $this->assertLessThan($all, $kadir);
        $this->assertGreaterThan(0, $kadir);

        $lot1 = $this->get('/sales-dashboard?lot=1')->assertOk()->viewData('pipeline');
        $this->assertSame([1], $lot1->keys()->all());
    }
}
