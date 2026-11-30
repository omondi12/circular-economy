<?php

namespace Tests\Feature;

use App\Models\ClientReport;
use App\Models\Contact;
use App\Models\GovernmentEntity;
use App\Models\SalesRequest;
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

    public function test_a_structured_report_classifies_the_lot_and_sets_the_next_action_but_not_the_stage(): void
    {
        $this->log([
            'lot' => 1, 'activity_outcome' => 'meeting_held', 'outcome' => 'Met procurement; they have 12 old vehicles to dispose of.',
            'contact_name' => 'Jane Wanjiru', 'contact_role' => 'Procurement Manager', 'contact_phone' => '0712345678', 'contact_procurement' => '1',
            'asset_types' => 'Old vehicles', 'estimated_value' => 1_500_000, 'documents_sent' => ['circular'],
            'waiting_on' => 'waiting_client', 'next_action_type' => 'send_documents', 'next_action_due' => today()->addDays(3)->toDateString(),
            'document' => UploadedFile::fake()->create('letter.pdf', 20),
        ])->assertRedirect()->assertSessionHasNoErrors();

        $report = ClientReport::sole();
        $opportunity = $this->client->opportunities()->sole();
        $this->assertSame([1, 'prospecting', 'waiting_client'], [$opportunity->lot, $opportunity->stage, $opportunity->status]);
        $this->assertSame([$opportunity->id, 'prospecting', 'Waiting on client'], [$report->opportunity_id, $report->stage, $report->current_stage]);
        $this->assertSame('Lot 1 · Sales stage 1 · Prospecting', $report->stageHeading());
        $this->assertSame(150_000_000, $opportunity->estimated_value_minor);
        $this->assertSame('Jane Wanjiru', $report->contact?->name ?? Contact::sole()->name);
        $this->assertSame(['send_documents', 'open'], [$opportunity->nextActions()->sole()->type, $opportunity->nextActions()->sole()->status]);
        Storage::disk('local')->assertExists($report->document_path);

        // Every report form has the new fields; the edit forms no longer change the stage
        foreach ([route('admin.clients.reports.index', $this->client), route('rm.clients.reports.index', $this->client)] as $form) {
            $this->get($form)->assertOk()->assertSee('name="activity_outcome"', false)->assertSee('name="next_action_due"', false)->assertSee('Disposal intelligence')->assertSee('multipart/form-data', false);
        }
        $this->get(route('admin.reports.edit', $report))->assertOk()->assertDontSee('name="stage_choice"', false);
    }

    public function test_dates_are_checked_and_a_next_action_is_required(): void
    {
        $base = ['lot' => 2, 'activity_outcome' => 'reached', 'outcome' => 'Spoke to the hospital about medical waste.'];

        $this->log([...$base, 'report_date' => today()->addDay()->toDateString(), 'next_action_type' => 'call', 'next_action_due' => today()->addDays(2)->toDateString()])->assertSessionHasErrors('report_date');
        $this->log($base)->assertSessionHasErrors('next_action_type');
        $this->log([...$base, 'next_action_type' => 'call', 'next_action_due' => '2026-01-15'])->assertSessionHasErrors('next_action_due');
        $this->log([...$base, 'outcome' => 'Too short'])->assertSessionHasErrors('outcome');
        $this->assertSame(0, ClientReport::count());

        // "Not interested" needs no next action: it sends an account closing for approval instead
        $this->log([...$base, 'not_interested' => '1', 'not_interested_reason' => 'has_provider', 'revisit_date' => today()->addMonths(6)->toDateString()])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(['closing', 'supervisor_approved'], [SalesRequest::sole()->type, SalesRequest::sole()->status]);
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
        $this->assertSame('Stage 1 · Negotiation', ClientReport::sole()->stageHeading());

        // A report logged on the 27 Nov form, at Contracting
        ClientReport::create(['state_corporation_id' => $this->client->id, 'report_date' => '2026-11-28', 'engagement_type' => 'Phone call', 'outcome' => 'Awarded', 'lot' => 1, 'stage' => 'contracting', 'current_stage' => 'Contract awarded']);
        $analysis = app(ReportAnalysis::class)->build();
        $client = $analysis['clients']->first();
        $this->assertSame(['Contracting › Contract awarded', 'contracting', true], [$client['stage'], $client['phase'], $client['hot']]);
        $this->assertSame(1, collect($analysis['stages'])->firstWhere('stage', 'Contracting')['count']);
    }

    public function test_an_rm_reports_on_their_ministry_or_institution_like_any_client(): void
    {
        $rm = User::where('role', User::ROLE_RM)->sole();
        $ministry = GovernmentEntity::create(['name' => 'Ministry of Health', 'level' => 1, 'type' => 'ministry', 'assigned_rm_id' => $rm->id]);
        $other = GovernmentEntity::create(['name' => 'Ministry of Energy', 'level' => 1, 'type' => 'ministry']);

        $this->actingAs($rm)->get(route('rm.clients.index'))->assertOk()->assertSee('Ministry of Health')->assertDontSee('Ministry of Energy');
        $this->actingAs($rm)->get(route('rm.entities.reports.index', $other))->assertForbidden();
        $this->actingAs($rm)->get(route('rm.entities.reports.index', $ministry))->assertOk()->assertSee('name="activity_outcome"', false);

        $this->actingAs($rm)->post(route('rm.entities.reports.store', $ministry), [
            'report_date' => today()->toDateString(), 'engagement_type' => 'Physical visit', 'activity_outcome' => 'meeting_held', 'lot' => 2,
            'outcome' => 'Met the PS about hospital waste across the ministry.', 'contact_name' => 'Dr Achieng', 'next_action_type' => 'meeting', 'next_action_due' => today()->addWeek()->toDateString(),
        ])->assertRedirect(route('rm.entities.reports.index', $ministry))->assertSessionHasNoErrors();

        $report = ClientReport::sole();
        $this->assertSame([null, $ministry->id, 'Ministry of Health'], [$report->state_corporation_id, $report->government_entity_id, $report->clientName()]);
        $this->assertSame(2, $ministry->opportunities()->sole()->lot);
        $this->assertSame($ministry->id, Contact::sole()->government_entity_id);
        $this->get(route('reports.index'))->assertOk()->assertSee('Ministry of Health');
        $this->get(route('reports.analysis'))->assertOk()->assertSee('Ministry of Health');
    }
}
