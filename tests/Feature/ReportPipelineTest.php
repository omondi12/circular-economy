<?php

namespace Tests\Feature;

use App\Models\ClientReport;
use App\Models\StateCorporation;
use App\Models\User;
use App\Services\ReportAnalysis;
use App\Support\ClientReportOptions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Report stages as a pipeline per lot (2026-11-27): Negotiation (the 14 stages) then the lot's main stages, each
 * with sub-stages; an auction list or invoice can be attached at Auction or Finance.
 */
class ReportPipelineTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private StateCorporation $client;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'phone_number' => '254700000701']);
        $rm = User::factory()->create(['role' => User::ROLE_RM, 'name' => 'Janelyne Nekoye', 'phone_number' => '254700000702']);
        $this->client = StateCorporation::create(['name' => 'Kenya Power', 'classification' => 'State Corporation', 'phase' => StateCorporation::PHASE_TWO, 'assigned_rm_id' => $rm->id]);
    }

    /**
     * @param  array<string, mixed>  $fields
     */
    private function log(array $fields)
    {
        return $this->actingAs($this->admin)->post(route('admin.clients.reports.store', $this->client), [
            'report_date' => '2026-11-26', 'engagement_type' => 'Physical visit', 'outcome' => 'Met procurement', ...$fields,
        ]);
    }

    public function test_each_lot_has_its_pipeline(): void
    {
        $this->assertSame(['negotiation', 'contracting', 'assessment', 'lso', 'auction', 'finance'], array_keys(ClientReportOptions::PIPELINES[1]));
        $this->assertSame(['negotiation', 'contracting', 'service_provider', 'evaluation', 'lso', 'collection', 'collection_report', 'finance'], array_keys(ClientReportOptions::PIPELINES[2]));
        $this->assertSame(ClientReportOptions::STAGES, ClientReportOptions::PIPELINES[2]['negotiation']['subs']);
        $this->assertCount(7, ClientReportOptions::PIPELINES[1]['auction']['subs']);
    }

    public function test_a_report_records_the_lot_main_stage_sub_stage_and_an_auction_list(): void
    {
        $this->log(['lot' => 1, 'stage_choice' => 'auction::Auction date set', 'document' => UploadedFile::fake()->create('bidders.xlsx', 20)])
            ->assertRedirect()->assertSessionHasNoErrors();

        $report = ClientReport::sole();
        $this->assertSame([1, 'auction', 'Auction date set'], [$report->lot, $report->stage, $report->current_stage]);
        $this->assertSame('Lot 1 · Stage 5 · Auction', $report->stageHeading());
        $this->assertSame('bidders.xlsx', $report->document_original_filename);
        Storage::disk('local')->assertExists($report->document_path);

        $this->get(route('reports.index'))->assertOk()->assertSee('Lot 1 · Stage 5 · Auction')->assertSee('Auction date set')->assertSee('Auction list')->assertSee('bidders.xlsx');
        $this->get(route('reports.document', $report))->assertOk();

        // Every report form has the lot, the stage picker and the upload
        foreach ([route('admin.clients.reports.index', $this->client), route('admin.reports.edit', $report), route('rm.clients.reports.index', $this->client), route('rm.reports.edit', $report)] as $form) {
            $this->get($form)->assertOk()->assertSee('Lot 1 · Sale of disposal items')->assertSee('name="stage_choice"', false)->assertSee('multipart/form-data', false)->assertSee('Certificate of sale issued to the successful bidder', false)->assertSee('Collection report pending', false);
        }
    }

    public function test_the_stage_must_be_one_of_the_lots_and_documents_only_stay_where_they_belong(): void
    {
        // Auction is Lot 1 only
        $this->log(['lot' => 2, 'stage_choice' => 'auction::Auction done'])->assertSessionHasErrors('stage_choice');
        $this->assertSame(0, ClientReport::count());

        // A document at a stage that takes none is not kept
        $this->log(['lot' => 2, 'stage_choice' => 'service_provider::Provider selection', 'document' => UploadedFile::fake()->create('x.pdf', 5)])->assertSessionHasNoErrors();
        $report = ClientReport::sole();
        $this->assertSame([2, 'service_provider', 'Provider selection', null], [$report->lot, $report->stage, $report->current_stage, $report->document_path]);
        $this->assertSame('Lot 2 · Stage 3 · Service provider', $report->stageHeading());
    }

    public function test_reports_logged_before_are_negotiation_and_clients_past_it_are_hot(): void
    {
        // As before the change: no lot or stage columns
        $migration = require database_path('migrations/2026_11_27_114729_add_lot_stage_and_document_to_client_reports.php');
        $migration->down();
        DB::table('client_reports')->insert(['state_corporation_id' => $this->client->id, 'report_date' => '2026-11-20', 'engagement_type' => 'Phone call', 'outcome' => 'Old', 'current_stage' => 'Meeting held', 'created_at' => now(), 'updated_at' => now()]);
        $migration->up();
        $this->assertSame('negotiation', ClientReport::sole()->stage);
        $this->assertSame('Negotiation › Meeting held', ClientReport::sole()->stageLine());

        $this->log(['lot' => 1, 'stage_choice' => 'contracting::Contract awarded']);
        $analysis = app(ReportAnalysis::class)->build();
        $client = $analysis['clients']->first();
        $this->assertSame(['Contracting › Contract awarded', 'contracting', true], [$client['stage'], $client['phase'], $client['hot']]);
        $this->assertSame(1, collect($analysis['stages'])->firstWhere('stage', 'Contracting')['count']);
    }
}
