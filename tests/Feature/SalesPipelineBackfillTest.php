<?php

namespace Tests\Feature;

use App\Models\ClientReport;
use App\Models\Collection;
use App\Models\GovernmentEntity;
use App\Models\JobOrder;
use App\Models\Lso;
use App\Models\Opportunity;
use App\Models\ServiceOrder;
use App\Models\StateCorporation;
use App\Models\User;
use App\Services\PipelineBackfill;
use App\Support\SalesPipeline;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Phase B of Prompt v2 (2026-11-30): every client gets an opportunity that owns its stage, mapped from the old
 * reports; orders make their client Won.
 */
class SalesPipelineBackfillTest extends TestCase
{
    use RefreshDatabase;

    private User $rm;

    protected function setUp(): void
    {
        parent::setUp();
        $this->rm = User::factory()->create(['role' => User::ROLE_RM, 'phone_number' => '254700000901']);
    }

    private function client(string $name): StateCorporation
    {
        return StateCorporation::create(['name' => $name, 'classification' => 'State Corporation', 'phase' => StateCorporation::PHASE_TWO, 'assigned_rm_id' => $this->rm->id]);
    }

    private function report(StateCorporation $client, string $on, string $sub, ?int $lot = null, ?string $stage = null): ClientReport
    {
        return ClientReport::create([
            'state_corporation_id' => $client->id, 'rm_id' => $this->rm->id, 'report_date' => $on, 'engagement_type' => 'Phone call',
            'outcome' => 'Spoke to procurement', 'lot' => $lot, 'stage' => $stage, 'current_stage' => $sub,
        ]);
    }

    /**
     * Opportunities made when the clients were created are cleared, as for clients that existed before the switch.
     */
    private function asBeforeTheSwitch(): void
    {
        DB::table('opportunity_stage_histories')->delete();
        DB::table('opportunities')->delete();
    }

    public function test_the_fourteen_old_sub_stages_map_to_the_new_stages(): void
    {
        $this->assertSame(SalesPipeline::PROSPECTING, SalesPipeline::fromLegacy(null, 'Relevant contact person identified')['stage']);
        $this->assertSame(SalesPipeline::ENGAGEMENT, SalesPipeline::fromLegacy('negotiation', 'Meeting held')['stage']);
        $this->assertTrue(SalesPipeline::fromLegacy(null, 'Follow-up in progress')['review']);
        $this->assertSame(['proposal', 'pending'], array_values(array_intersect_key(SalesPipeline::fromLegacy(null, 'Proceed or not'), array_flip(['stage', 'go_no_go']))));
        $this->assertSame(SalesPipeline::CONTRACTING, SalesPipeline::fromLegacy(null, 'Negotiation completed')['stage']);
        $this->assertSame(SalesPipeline::NOT_INTERESTED, SalesPipeline::fromLegacy(null, 'Not interested')['outcome']);
        $this->assertSame([null, SalesPipeline::WAITING_CLIENT], [SalesPipeline::fromLegacy(null, 'Awaiting response')['stage'], SalesPipeline::fromLegacy(null, 'Awaiting response')['status']]);
        $this->assertSame(['closing', 'won', 'auction'], [SalesPipeline::fromLegacy('auction', 'Auction date set')['stage'], SalesPipeline::fromLegacy('auction', 'Auction date set')['outcome'], SalesPipeline::fromLegacy('auction', 'Auction date set')['execution']]);
        $this->assertCount(14, SalesPipeline::LEGACY_SUB_STAGES);
    }

    public function test_every_client_gets_a_stage_from_its_reports_or_prospecting_and_orders_make_it_won(): void
    {
        $kebs = $this->client('Kenya Bureau of Standards');
        $this->report($kebs, '2026-10-01', 'Meeting held');
        $this->report($kebs, '2026-11-20', 'Awaiting response');

        $knec = $this->client('Kenya National Examinations Council');
        $this->report($knec, '2026-11-25', 'Negotiation completed');

        $weru = $this->client('Weru Technical and Vocational College');
        $this->report($weru, '2026-11-10', 'Not interested');

        $kplc = $this->client('Kenya Power');
        $this->report($kplc, '2026-11-28', 'Auction date set', 1, 'auction');

        $ahb = $this->client('Affordable Housing Board');
        $this->report($ahb, '2026-11-15', 'Follow-up in progress');
        Lso::create([
            'reference_number' => 'AHB/DISPOSAL/001/2026-2027', 'user_id' => $this->rm->id, 'customer_name' => 'Affordable Housing Board',
            'state_corporation_id' => $ahb->id, 'original_amount_minor' => 0, 'issue_date' => '2026-11-20', 'document_path' => 'lso-documents/x.pdf', 'document_original_filename' => 'x.pdf',
        ]);

        $hospital = GovernmentEntity::create(['name' => 'Mwai Kibaki Referral Hospital', 'level' => GovernmentEntity::LEVEL_INSTITUTION, 'type' => 'institution']);
        $order = ServiceOrder::create(['reference_number' => '0044', 'customer_name' => 'Mwai Kibaki Referral Hospital', 'user_id' => $this->rm->id, 'document_path' => 'x.pdf', 'document_original_filename' => 'x.pdf']);
        Collection::create([
            'entity_type' => 'institution', 'institution_id' => $hospital->id, 'entity_name' => $hospital->name, 'contact_person_name' => 'Gideon', 'contact_person_number' => '0724629641',
            'lot' => 2, 'category' => 'medical_waste', 'subcategory' => 'infectious', 'unit' => 'kg', 'quantity' => 40, 'collection_date' => '2026-11-01',
            'user_id' => $this->rm->id, 'relationship_manager' => $this->rm->name, 'collected_by' => $this->rm->name, 'service_order_id' => $order->id,
        ]);
        $ministry = GovernmentEntity::create(['name' => 'Ministry of Health', 'level' => GovernmentEntity::LEVEL_MINISTRY, 'type' => 'ministry']);
        $quiet = $this->client('Kenya Ports Authority');

        $this->asBeforeTheSwitch();
        $result = app(PipelineBackfill::class)->run();

        $this->assertSame([5, 3, 1, 1], [$result['from_reports'], $result['without_reports'], $result['lsos_linked'], $result['service_orders_linked']]);
        $opportunity = fn ($client) => $client->opportunities()->sole();

        // "Awaiting response" keeps the stage of the report before it
        $this->assertSame([SalesPipeline::ENGAGEMENT, SalesPipeline::WAITING_CLIENT, 'high'], [$opportunity($kebs)->stage, $opportunity($kebs)->status, $opportunity($kebs)->migrated_stage_confidence]);
        $this->assertSame(SalesPipeline::CONTRACTING, $opportunity($knec)->stage);
        $this->assertSame(SalesPipeline::NOT_INTERESTED, $opportunity($weru)->outcome);
        $this->assertSame([1, 'won', 'auction'], [$opportunity($kplc)->lot, $opportunity($kplc)->outcome, $opportunity($kplc)->legacy_execution_stage]);

        // The order wins the client: the "to be confirmed" opportunity takes the order's lot
        $this->assertSame([1, 'won'], [$opportunity($ahb)->lot, $opportunity($ahb)->outcome]);
        $this->assertSame($opportunity($ahb)->id, Lso::sole()->opportunity_id);
        $this->assertSame([2, 'won'], [$opportunity($hospital)->lot, $opportunity($hospital)->outcome]);
        $this->assertSame([SalesPipeline::PROSPECTING, 'low', 0], [$opportunity($quiet)->stage, $opportunity($quiet)->migrated_stage_confidence, $opportunity($quiet)->lot]);
        $this->assertSame(SalesPipeline::PROSPECTING, $opportunity($ministry)->stage);

        // Reports link to their opportunity; every change is in the history with its source
        $this->assertSame(2, $opportunity($kebs)->reports()->count());
        $this->assertSame(['migration', 'migration'], $opportunity($ahb)->history->pluck('source')->all());

        $check = app(PipelineBackfill::class)->verify();
        $this->assertSame([8, 0, 0, 0], [$check['clients'], $check['clients_without_stage'], $check['lsos_unlinked'], $check['service_orders_unlinked']]);
        $this->assertSame($check['opportunities'], array_sum($check['by_stage']) + array_sum($check['by_outcome']));

        // Every existing order and the client reported at auction become legacy job orders; collections move onto them
        $this->assertSame(3, $result['legacy_job_orders']);
        $this->assertSame([1, 'lso_registered'], [JobOrder::where('lso_id', Lso::sole()->id)->sole()->lot, JobOrder::where('lso_id', Lso::sole()->id)->sole()->stage]);
        $hospitalJob = JobOrder::where('service_order_id', $order->id)->sole();
        $this->assertSame(['collection', 1, true], [$hospitalJob->stage, $hospitalJob->collections()->count(), $hospitalJob->legacy]);
        $this->assertSame('auction', JobOrder::where('opportunity_id', $opportunity($kplc)->id)->sole()->stage);

        // Running it again changes nothing
        $this->assertSame([0, 0, 0, 0, 0], array_values(array_intersect_key(app(PipelineBackfill::class)->run(), array_flip(['from_reports', 'without_reports', 'lsos_linked', 'service_orders_linked', 'legacy_job_orders']))));
        $this->artisan('pipeline:backfill --check')->assertSuccessful()->expectsOutputToContain('Every client has a stage.');
    }

    public function test_a_new_client_starts_at_prospecting_and_reports_later_reuse_that_opportunity(): void
    {
        $client = $this->client('Kenya Railways');

        $opportunity = $client->opportunities()->sole();
        $this->assertSame([0, SalesPipeline::PROSPECTING, 'system'], [$opportunity->lot, $opportunity->stage, $opportunity->history->sole()->source]);
        $this->assertNotNull(GovernmentEntity::create(['name' => 'State Department for Housing', 'level' => 2, 'type' => 'state_department'])->opportunities()->sole());

        $this->report($client, '2026-11-29', 'Contract awarded', 2, 'contracting');
        app(PipelineBackfill::class)->run();

        $this->assertSame([2, SalesPipeline::CONTRACTING], [$client->opportunities()->sole()->lot, $client->opportunities()->sole()->stage]);
    }

    public function test_the_database_refuses_a_bad_stage_or_an_opportunity_for_two_clients(): void
    {
        $opportunity = Opportunity::factory()->create();
        $ministry = GovernmentEntity::create(['name' => 'Ministry of Energy', 'level' => 1, 'type' => 'ministry']);

        foreach ([['stage' => 'Follow-up in progress'], ['status' => 'awaiting'], ['government_entity_id' => $ministry->id]] as $bad) {
            try {
                DB::transaction(fn () => DB::table('opportunities')->where('id', $opportunity->id)->update($bad));
                $this->fail('Accepted '.json_encode($bad));
            } catch (QueryException) {
                $this->assertSame(SalesPipeline::PROSPECTING, $opportunity->fresh()->stage);
            }
        }
    }

    public function test_an_opportunity_needs_reassignment_when_its_rm_is_gone_or_has_no_supervisor(): void
    {
        $supervisor = User::factory()->create(['role' => User::ROLE_SUPERVISOR, 'phone_number' => '254700000902']);
        $client = $this->client('Kenya Pipeline');

        $this->assertTrue($client->opportunities()->sole()->needsReassignment());

        $this->rm->update(['supervisor_id' => $supervisor->id]);
        $this->assertFalse($client->opportunities()->sole()->needsReassignment());

        $this->rm->update(['is_active' => false]);
        $this->assertTrue($client->opportunities()->sole()->needsReassignment());
    }

    public function test_orders_reset_to_zero_keeps_reports_and_reopens_won_clients(): void
    {
        $client = $this->client('Affordable Housing Board');
        $this->report($client, '2026-11-15', 'Meeting held');
        Lso::create(['reference_number' => 'AHB/1', 'user_id' => $this->rm->id, 'customer_name' => 'AHB', 'state_corporation_id' => $client->id, 'original_amount_minor' => 0, 'issue_date' => '2026-11-20', 'document_path' => 'x.pdf', 'document_original_filename' => 'x.pdf']);
        app(PipelineBackfill::class)->run();
        $this->assertSame('won', $client->opportunities()->sole()->outcome);

        $this->artisan('wic:reset-orders --dry-run')->assertSuccessful()->expectsOutputToContain('Dry run');
        $this->assertSame(1, Lso::count());

        Storage::fake('local');
        $this->artisan('wic:reset-orders --force')->assertSuccessful();
        $this->assertSame([0, 0, 1], [Lso::count(), JobOrder::count(), ClientReport::count()]);
        $opportunity = $client->opportunities()->sole();
        $this->assertSame([null, SalesPipeline::ENGAGEMENT], [$opportunity->outcome, $opportunity->stage]);
        $this->assertCount(1, Storage::disk('local')->files('backups'));
    }
}
