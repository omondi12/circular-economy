<?php

namespace Tests\Feature;

use App\Models\ClientReport;
use App\Models\StateCorporation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The stage pipeline on the LSO execution page (2026-11-29): each reported client at the stage of its latest report,
 * per lot, with the clients at each stage.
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

    public function test_each_client_stands_once_at_its_latest_reports_stage_per_lot(): void
    {
        $response = $this->get('/lso-execution?key=boss-key')->assertOk()
            ->assertSee('Stage pipeline')->assertSee('Lot 1 · Sale of disposal items')->assertSee('Lot 2 · Disposal services')
            ->assertSee('Lot not recorded')->assertSee('Collection of materials')->assertSee('Certificate of sale issued to the successful bidder')
            ->assertSee('Kenya Power')->assertSee('Register bidders')->assertSee('Auction list');

        $pipeline = $response->viewData('pipeline');
        $this->assertSame(4, $pipeline['clients']);
        $this->assertSame([1, 2, 0], array_column($pipeline['lots'], 'lot'));

        $lot1 = collect($pipeline['lots'][0]['stages'])->keyBy('key');
        $this->assertSame(['negotiation' => 0, 'contracting' => 1, 'assessment' => 0, 'lso' => 0, 'auction' => 1, 'finance' => 0], $lot1->map->count->all());
        $this->assertSame(5, $lot1['auction']['number']);
        $this->assertSame(1, collect($lot1['auction']['subs'])->firstWhere('label', 'Auction date set')['count']);
        $this->assertSame(['Kenya Power'], collect($lot1['auction']['clients'])->map(fn ($c) => $c['client']->name)->all());
        $this->assertSame('Allan Sifuna', $lot1['auction']['clients'][0]['supervisor']->name);

        $lot2 = collect($pipeline['lots'][1]['stages'])->keyBy('key');
        $this->assertSame(6, $lot2['collection']['number']);
        $this->assertSame(1, $lot2['collection']['count']);
        $this->assertSame(1, $pipeline['lots'][2]['stages'][0]['count']);
    }

    public function test_the_supervisor_and_lot_filters_narrow_the_pipeline(): void
    {
        $pipeline = $this->get('/lso-execution?key=boss-key&supervisor_id='.$this->kadir->id)->assertOk()->viewData('pipeline');
        $this->assertSame(2, $pipeline['clients']);
        $this->assertSame([0, 1, 1], array_column($pipeline['lots'], 'count'));

        $pipeline = $this->get('/lso-execution?kind=sale')->assertOk()->viewData('pipeline');
        $this->assertSame([1], array_column($pipeline['lots'], 'lot'));
        $this->assertSame(2, $pipeline['clients']);
    }
}
