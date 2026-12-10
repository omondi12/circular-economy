<?php

namespace Tests\Feature;

use App\Models\ClientReport;
use App\Models\Contact;
use App\Models\GovernmentEntity;
use App\Models\JobOrder;
use App\Models\JobOrderAsk;
use App\Models\Lso;
use App\Models\LsoLot;
use App\Models\LsoPayment;
use App\Models\Opportunity;
use App\Models\SalesRequest;
use App\Models\StateCorporation;
use App\Models\User;
use App\Services\ApprovalService;
use App\Services\ExecutionDashboard;
use App\Support\SalesPipeline;
use Database\Seeders\SalesExecutionDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Prompt v2 phases C to F (2026-11-30), end to end: the RM's report and stage moves, Go/No-Go, the job order going
 * through the supervisor and the Head of Sales, execution by the Execution Manager, and the dashboards and feed.
 */
class SalesExecutionFlowTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $headOfSales;

    private User $headOfOps;

    private User $salesAdmin;

    private User $executionAdmin;

    private User $supervisor;

    private User $rm;

    private User $otherRm;

    private User $manager;

    private StateCorporation $client;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config(['services.public_dashboard.key' => 'boss-key', 'services.agent360.key' => 'a360-key']);
        $phone = 254700001000;
        $make = function (string $role, string $name, array $extra = []) use (&$phone) {
            return User::factory()->create(['role' => $role, 'name' => $name, 'phone_number' => (string) $phone++, ...$extra]);
        };

        $this->admin = $make(User::ROLE_ADMIN, 'Admin');
        $this->headOfSales = $make(User::ROLE_HEAD_OF_SALES, 'Hannah Head of Sales');
        $this->headOfOps = $make(User::ROLE_HEAD_OF_OPERATIONS, 'Oscar Head of Ops');
        $this->salesAdmin = $make(User::ROLE_SALES_ADMIN, 'Josephine Sales Admin');
        $this->executionAdmin = $make(User::ROLE_EXECUTION_ADMIN, 'Joy Execution Admin');
        $this->supervisor = $make(User::ROLE_SUPERVISOR, 'Allan Sifuna');
        $this->rm = $make(User::ROLE_RM, 'Grace Wambui', ['supervisor_id' => $this->supervisor->id]);
        $this->otherRm = $make(User::ROLE_RM, 'Zamar Muthoni', ['supervisor_id' => $this->supervisor->id]);
        $this->manager = $make(User::ROLE_EXECUTION_MANAGER, 'Esther Execution');
        $this->client = StateCorporation::create(['name' => 'Kenya Power', 'classification' => 'State Corporation', 'phase' => StateCorporation::PHASE_TWO, 'assigned_rm_id' => $this->rm->id]);
    }

    public function test_admin_dashboard_splits_sales_execution_and_finance_pipelines(): void
    {
        $clients = collect(['KenGen', 'KPA', 'KAA'])->map(fn (string $name) => StateCorporation::create(['name' => $name, 'classification' => 'State Corporation', 'phase' => StateCorporation::PHASE_TWO, 'assigned_rm_id' => $this->rm->id]));
        $clients[0]->opportunities()->update(['stage' => SalesPipeline::CLOSING]);
        $clients[1]->opportunities()->update(['stage' => SalesPipeline::CLOSING, 'outcome' => SalesPipeline::WON]);
        $clients[2]->opportunities()->update(['stage' => SalesPipeline::NEGOTIATION, 'outcome' => 'lost']);

        $job = fn (string $number, array $extra) => JobOrder::create(['number' => $number, 'state_corporation_id' => $this->client->id, 'lot' => 2, 'rm_id' => $this->rm->id, 'stage' => 'collection', 'value_minor' => 100, ...$extra]);
        $job('JO-2026-0001', ['status' => 'in_progress', 'stage_changed_at' => now()->subDays(20), 'accepted_at' => now()]);
        $job('JO-2026-0002', ['status' => 'completed', 'stage' => 'finance_handoff', 'stage_changed_at' => now(), 'completed_at' => now()]);

        Lso::create([
            'reference_number' => 'LSO-1', 'user_id' => $this->rm->id, 'customer_name' => 'KPA', 'original_amount_minor' => 50_000_000,
            'issue_date' => now()->subDays(40), 'status' => Lso::STATUS_RECORDED, 'document_path' => 'lso-documents/fake.pdf',
            'document_original_filename' => 'fake.pdf', 'document_mime' => 'application/pdf', 'created_by' => $this->rm->id,
        ]);

        $response = $this->actingAs($this->admin)->get(route('admin.dashboard'))->assertOk()
            ->assertSee('Sales Pipeline')->assertSee('Execution Pipeline')->assertSee('Finance Pipeline')
            ->assertSee('1 became job orders · 1 dropped')
            ->assertSee('KES 500,000')
            ->assertViewHas('pipeline', fn (array $p) => $p['won'] === 1 && $p['dropped'] === 1 && $p['stages'][SalesPipeline::CLOSING] === 1 && $p['stages'][SalesPipeline::PROSPECTING] === 1);
        $execution = $response->viewData('execution');
        $this->assertSame([2, 1, 1, 1], [$execution['count'], $execution['in_progress'], $execution['stalled'], $execution['completed']]);
        $finance = $response->viewData('finance');
        $this->assertSame([1, 50_000_000, 0, 50_000_000, 1], [$finance['count'], $finance['value'], $finance['received'], $finance['balance'], $finance['stale']]);
    }

    public function test_each_rm_sees_the_sales_pipeline_of_their_own_clients(): void
    {
        $theirs = StateCorporation::create(['name' => 'KenGen', 'classification' => 'State Corporation', 'phase' => StateCorporation::PHASE_TWO, 'assigned_rm_id' => $this->otherRm->id]);
        $theirs->opportunities()->update(['stage' => SalesPipeline::NEGOTIATION]);
        $this->client->opportunities()->update(['stage' => SalesPipeline::CONTRACTING]);

        $this->actingAs($this->rm)->get(route('rm.dashboard'))->assertOk()->assertSee('My Sales Pipeline')
            ->assertViewHas('pipeline', fn (array $p) => $p['stages'][SalesPipeline::CONTRACTING] === 1 && $p['stages'][SalesPipeline::NEGOTIATION] === 0 && array_sum($p['stages']) === 1);
        $this->actingAs($this->otherRm)->get(route('rm.dashboard'))->assertOk()
            ->assertViewHas('pipeline', fn (array $p) => $p['stages'][SalesPipeline::NEGOTIATION] === 1 && array_sum($p['stages']) === 1);
    }

    public function test_the_execution_manager_plans_a_job_order_and_the_head_of_operations_reviews_it(): void
    {
        $jo = JobOrder::create(['number' => 'JO-2026-0001', 'state_corporation_id' => $this->client->id, 'lot' => 2, 'rm_id' => $this->rm->id, 'execution_manager_id' => $this->manager->id,
            'stage' => 'received', 'status' => 'in_progress', 'value_minor' => 100, 'start_date' => today()->subDays(3), 'stage_changed_at' => now(), 'accepted_at' => now()]);
        $this->assertTrue($jo->slaBreached()); // before a plan: past the required start date, still at "received"

        $plan = fn (array $extra = []) => ['start_date' => today()->addDay()->toDateString(), 'end_date' => today()->addDays(20)->toDateString(), 'collaborators' => 'Peter Otieno',
            'notes' => 'Two trucks on day one', 'milestones' => [['title' => 'Site visit', 'due_date' => today()->addDays(2)->toDateString()], ['title' => 'Loading', 'due_date' => ''], ['title' => '', 'due_date' => ''], ['title' => '', 'due_date' => ''], ['title' => '', 'due_date' => '']], ...$extra];

        $this->actingAs($this->otherRm)->post(route('execution.plan.save', $jo), $plan())->assertForbidden();
        $this->actingAs($this->manager)->get(route('execution.show', $jo))->assertOk()->assertSee('Make the execution plan')->assertSee('Kenya Power');
        $this->actingAs($this->manager)->post(route('execution.plan.save', $jo), $plan(['end_date' => today()->toDateString()]))->assertSessionHasErrors('end_date');
        $this->actingAs($this->manager)->post(route('execution.plan.save', $jo), $plan())->assertSessionHasNoErrors();

        $saved = $jo->executionPlan()->sole();
        $this->assertSame(['submitted', 'Peter Otieno', 2], [$saved->status, $saved->collaborators, count($saved->milestones)]);
        $this->assertNull($saved->milestones[1]['due_date']);
        $this->assertFalse($jo->fresh()->slaBreached()); // the plan's dates are the SLA now

        // Up to ten milestones (2026-12-09, the boss), not eleven
        $milestones = fn (int $count) => array_map(fn ($n) => ['title' => 'Step '.$n, 'due_date' => today()->addDays($n)->toDateString()], range(1, $count));
        $this->actingAs($this->manager)->post(route('execution.plan.save', $jo), $plan(['milestones' => $milestones(11)]))->assertSessionHasErrors('milestones');
        $this->actingAs($this->manager)->post(route('execution.plan.save', $jo), $plan(['milestones' => $milestones(10)]))->assertSessionHasNoErrors();
        $this->assertCount(10, $saved->fresh()->milestones);
        $this->actingAs($this->manager)->get(route('execution.show', $jo))->assertOk()->assertSee('up to 10')->assertSee('Step 10')->assertSee('Add another milestone');
        $this->actingAs($this->manager)->post(route('execution.plan.save', $jo), $plan())->assertSessionHasNoErrors();

        // To the Head of Execution
        $this->actingAs($this->headOfOps)->get(route('execution.index'))->assertOk()->assertSee('Execution plans to review')->assertSee('JO-2026-0001');
        $this->actingAs($this->manager)->post(route('execution.plan.review', $saved), ['action' => 'approve'])->assertForbidden();
        $this->actingAs($this->headOfOps)->post(route('execution.plan.review', $saved), ['action' => 'return'])->assertSessionHasErrors('comment');
        $this->actingAs($this->headOfOps)->post(route('execution.plan.review', $saved), ['action' => 'return', 'comment' => 'Add the weighbridge step'])->assertSessionHasNoErrors();
        $this->assertSame('returned', $saved->fresh()->status);

        $this->actingAs($this->manager)->post(route('execution.plan.save', $jo), $plan(['notes' => 'With the weighbridge step']))->assertSessionHasNoErrors();
        $this->assertSame(['submitted', null], [$saved->fresh()->status, $saved->fresh()->review_comment]);
        $this->actingAs($this->headOfOps)->post(route('execution.plan.review', $saved), ['action' => 'approve'])->assertSessionHasNoErrors();
        $this->assertSame('approved', $saved->fresh()->status);
        $this->actingAs($this->headOfOps)->post(route('execution.plan.review', $saved), ['action' => 'approve'])->assertSessionHasErrors('action');

        // Past the plan's end date and still open: an SLA breach on the dashboard
        $saved->update(['start_date' => today()->subDays(10), 'end_date' => today()->subDay()]);
        $this->assertTrue($jo->fresh()->slaBreached());
        $this->assertSame(1, app(ExecutionDashboard::class)->build(['kind' => '', 'manager_id' => '', 'from' => '', 'to' => ''])['totals']['sla_breaches']);
    }

    private function report(array $fields = [])
    {
        return $this->actingAs($this->rm)->post(route('rm.clients.reports.store', $this->client), [
            'report_date' => today()->toDateString(), 'engagement_type' => 'Physical visit', 'activity_outcome' => 'meeting_held', 'lot' => 1,
            'outcome' => 'Met the procurement team about their old vehicles.', 'next_action_type' => 'call', 'next_action_due' => today()->addDays(2)->toDateString(), ...$fields,
        ]);
    }

    private function move(User $user, Opportunity $o, string $to, array $criteria = [])
    {
        return $this->actingAs($user)->post(route('pipeline.move', $o), ['stage' => $to, 'note' => 'Moving on after the meeting', 'criteria' => $criteria]);
    }

    public function test_the_full_flow_from_report_to_finance_handoff(): void
    {
        $this->report()->assertSessionHasNoErrors();
        $o = $this->client->opportunities()->sole();
        $this->assertSame([1, SalesPipeline::PROSPECTING], [$o->lot, $o->stage]);

        // No supervisor approval between stages (the boss): the RM moves forward, back or skips with a note
        $this->move($this->rm, $o, SalesPipeline::ENGAGEMENT, [])->assertSessionHasNoErrors();
        $this->actingAs($this->rm)->post(route('pipeline.move', $o), ['stage' => SalesPipeline::PROPOSAL, 'note' => ''])->assertSessionHasErrors();
        $this->move($this->rm, $o->fresh(), SalesPipeline::NEGOTIATION, SalesPipeline::EXIT_CRITERIA[SalesPipeline::ENGAGEMENT])->assertSessionHasNoErrors();
        $this->assertStringContainsString('Done: Meeting held', $o->fresh()->history->last()->note);
        $this->move($this->rm, $o->fresh(), SalesPipeline::CLOSING)->assertSessionHasNoErrors();
        $o->refresh();
        $this->assertSame([SalesPipeline::CLOSING, 'rm'], [$o->stage, $o->history->last()->source]);
        $this->actingAs($this->otherRm)->post(route('pipeline.move', $o), ['stage' => SalesPipeline::NEGOTIATION, 'note' => 'Not my client'])->assertForbidden();

        // Job Order Form: the Sales Admin fills it (RMs ask them); Lot 1 carries no value but brings its LSO
        $this->actingAs($this->rm)->get(route('approvals.create', ['type' => 'job_order', 'opportunity' => $o->id]))->assertForbidden();
        $this->actingAs($this->salesAdmin)->get(route('approvals.create', ['type' => 'job_order', 'opportunity' => $o->id]))->assertOk()->assertSee('Asset or waste types')->assertSee('LSO document');
        $fields = ['type' => 'job_order', 'opportunity_id' => $o->id, 'items' => '12 old vehicles and scrap metal', 'location' => 'Stima Plaza',
            'site_contact' => 'Jane 0712345678', 'value' => 999, 'reference' => 'KPLC/LSO/001', 'reference_date' => today()->toDateString(),
            'rm_comments' => 'Award letter received this week'];
        $this->actingAs($this->salesAdmin)->post(route('approvals.store'), $fields)->assertSessionHasErrors('lso_amount');
        $this->actingAs($this->salesAdmin)->post(route('approvals.store'), [...$fields, 'lso_amount' => 1_500_000])->assertSessionHasErrors('lso_document');
        $this->actingAs($this->salesAdmin)->post(route('approvals.store'), [...$fields, 'lso_amount' => 1_500_000, 'lso_document' => UploadedFile::fake()->create('lso.pdf', 10, 'application/pdf')])->assertSessionHasNoErrors();
        $request = SalesRequest::sole();
        $this->assertSame(['supervisor_approved', 0, $this->rm->id, $this->salesAdmin->id], [$request->status, $request->data['value'], $request->rm_id, $request->submitted_by]);

        // Straight to the Head of Sales; the RM sees it under their client but can't approve
        $this->actingAs($this->rm)->get(route('approvals.show', $request))->assertOk();
        $this->actingAs($this->rm)->post(route('approvals.act', $request), ['action' => 'approve'])->assertSessionHasErrors('action');
        $this->actingAs($this->headOfSales)->post(route('approvals.act', $request), ['action' => 'approve'])->assertSessionHasNoErrors();

        // The job order counts for the client's RM, and its LSO is recorded under them
        $jobOrder = JobOrder::sole();
        $this->assertSame(['received', 'in_progress', 1, 0, $this->rm->id], [$jobOrder->stage, $jobOrder->status, $jobOrder->lot, $jobOrder->value_minor, $jobOrder->rm_id]);
        $this->assertSame(SalesPipeline::WON, $o->fresh()->outcome);
        $this->assertSame(['submit', 'approve'], $request->fresh()->steps->pluck('action')->all());
        $lso = Lso::sole();
        $this->assertSame(['KPLC/LSO/001', 150_000_000, $this->rm->id, $this->client->id, $lso->id], [$lso->reference_number, $lso->original_amount_minor, $lso->user_id, $lso->state_corporation_id, $jobOrder->lso_id]);

        // Execution: the Head of Execution assigns; only the assigned Execution Manager updates
        $this->actingAs($this->manager)->post(route('execution.advance', $jobOrder))->assertForbidden();
        $this->actingAs($this->headOfOps)->post(route('execution.assign', $jobOrder), ['execution_manager_id' => $this->manager->id])->assertSessionHasNoErrors();
        $this->actingAs($this->manager)->post(route('execution.advance', $jobOrder))->assertSessionHasNoErrors();
        $this->assertSame('assessment', $jobOrder->fresh()->stage);

        // Assessment needs its report; the auction needs its value
        $this->actingAs($this->manager)->post(route('execution.advance', $jobOrder), ['note' => 'Done'])->assertSessionHasErrors('stage');
        $this->actingAs($this->manager)->post(route('execution.advance', $jobOrder), ['document' => UploadedFile::fake()->create('assessment.pdf', 10)])->assertSessionHasNoErrors();
        // The LSO came with the job order: nothing to register again, and the LSO stage is already met
        $this->actingAs($this->manager)->post(route('execution.register-order', $jobOrder), ['reference' => 'KPLC/LSO/001', 'order_date' => today()->toDateString(), 'document' => UploadedFile::fake()->create('lso.pdf', 10, 'application/pdf')])->assertSessionHasErrors('reference');

        // The collection is recorded by the Execution Manager and credited to the RM
        $this->actingAs($this->manager)->post(route('execution.collections.store', $jobOrder), [
            'category' => 'motor_vehicles', 'subcategory' => 'cars', 'unit' => 'units', 'quantity' => 12, 'collection_date' => today()->toDateString(),
            'contact_person_name' => 'Jane', 'contact_person_number' => '0712345678',
        ])->assertSessionHasNoErrors();
        $collection = $jobOrder->collections()->sole();
        $this->assertSame([$this->rm->id, $this->manager->id, $lso->id], [$collection->user_id, $collection->recorded_by, $collection->lso_id]);

        $this->actingAs($this->manager)->post(route('execution.advance', $jobOrder))->assertSessionHasNoErrors();
        $this->actingAs($this->manager)->post(route('execution.advance', $jobOrder))->assertSessionHasErrors('stage');
        $this->actingAs($this->manager)->post(route('execution.auction-value', $jobOrder), ['value' => 2_400_000])->assertSessionHasNoErrors();
        $this->assertSame(240_000_000, $lso->fresh()->original_amount_minor);
        $this->actingAs($this->manager)->post(route('execution.advance', $jobOrder))->assertSessionHasNoErrors();

        $jobOrder->refresh();
        $this->assertSame(['finance_handoff', 'completed', 100], [$jobOrder->stage, $jobOrder->status, $jobOrder->progress()['pct']]);

        // Read only for sales; on the dashboards and the feed
        $this->actingAs($this->rm)->get(route('execution.show', $jobOrder))->assertOk()->assertDontSee('Record a collection');
        $this->actingAs($this->rm)->get(route('pipeline.show', $o))->assertOk()->assertSee($jobOrder->number);
        $this->get('/lso-execution?key=boss-key')->assertOk()->assertSee($jobOrder->number)->assertSee('Esther Execution');
        $this->get('/sales-dashboard?key=boss-key')->assertOk()->assertSee('Grace Wambui');
        $this->withToken('a360-key')->getJson('/api/agent360/v2/records?type=job_orders')->assertOk()
            ->assertJsonPath('version', 2)->assertJsonPath('data.0.number', $jobOrder->number)->assertJsonPath('data.0.status', 'completed');
        $this->withToken('a360-key')->getJson('/api/agent360/v2/records?type=opportunities&since='.urlencode(now()->addMinute()->toIso8601String()))->assertOk()->assertJsonCount(0, 'data');
        $this->withToken('a360-key')->getJson('/api/agent360/v2/records?type=nope')->assertStatus(422);
    }

    public function test_returned_requests_come_back_as_a_new_version_and_closings_set_the_outcome(): void
    {
        $o = $this->client->opportunities()->sole();
        $send = fn () => $this->actingAs($this->rm)->post(route('approvals.store'), ['type' => 'closing', 'opportunity_id' => $o->id, 'closing_type' => 'dormant', 'reason' => 'Budget frozen until July', 'revisit_date' => today()->addMonths(6)->toDateString(), 'rm_comments' => 'They asked us to come back']);

        $send()->assertSessionHasNoErrors();
        $send()->assertSessionHasErrors('type'); // one waiting at a time
        $request = SalesRequest::sole();

        $this->actingAs($this->supervisor)->post(route('approvals.act', $request), ['action' => 'return'])->assertSessionHasErrors('comment');
        $this->actingAs($this->supervisor)->post(route('approvals.act', $request), ['action' => 'return', 'comment' => 'Add the competitor'])->assertSessionHasNoErrors();
        $this->actingAs($this->rm)->get(route('pipeline.my-day'))->assertOk()->assertSee('returned');

        $this->actingAs($this->rm)->put(route('approvals.resubmit', $request), ['closing_type' => 'dormant', 'reason' => 'Budget frozen until July', 'competitor' => 'None yet', 'revisit_date' => today()->addMonths(6)->toDateString(), 'rm_comments' => 'Added the competitor'])->assertSessionHasNoErrors();
        $this->assertSame([2, 'submitted'], [$request->fresh()->version, $request->fresh()->status]);

        $this->actingAs($this->supervisor)->post(route('approvals.act', $request), ['action' => 'approve'])->assertSessionHasNoErrors();
        $this->actingAs($this->headOfSales)->post(route('approvals.act', $request), ['action' => 'approve'])->assertSessionHasNoErrors();
        $o->refresh();
        $this->assertSame(['dormant', 'approval'], [$o->outcome, $o->history->last()->source]);
        $this->assertNotNull($o->revisit_date);
    }

    public function test_a_delete_request_is_blocked_by_open_work_and_archives_the_client_when_approved(): void
    {
        $o = $this->client->opportunities()->sole();
        $job = JobOrder::create(['number' => 'JO-2026-0009', 'state_corporation_id' => $this->client->id, 'lot' => 2, 'stage' => 'received', 'status' => 'in_progress', 'stage_changed_at' => now()]);
        $ask = fn () => $this->actingAs($this->rm)->post(route('approvals.store'), ['type' => 'delete', 'opportunity_id' => $o->id, 'reason' => 'This is a duplicate of KPLC Ltd']);

        $ask()->assertSessionHasErrors('type');
        $job->update(['status' => 'cancelled']);
        $ask()->assertSessionHasNoErrors();
        $request = SalesRequest::sole();
        $this->actingAs($this->supervisor)->post(route('approvals.act', $request), ['action' => 'approve']);
        $this->actingAs($this->headOfSales)->post(route('approvals.act', $request), ['action' => 'approve'])->assertSessionHasNoErrors();

        $this->assertSoftDeleted($this->client);
        $this->assertSame('archived', $o->fresh()->outcome);
        $this->assertSame('Kenya Power', $request->fresh()->client()->name);
    }

    public function test_who_sees_what(): void
    {
        $theirs = StateCorporation::create(['name' => 'KenGen', 'classification' => 'State Corporation', 'phase' => StateCorporation::PHASE_TWO, 'assigned_rm_id' => $this->otherRm->id]);
        $mine = $this->client->opportunities()->sole();
        $other = $theirs->opportunities()->sole();

        $this->actingAs($this->rm)->get(route('pipeline.show', $other))->assertForbidden();
        $this->actingAs($this->rm)->get(route('pipeline.index', ['view' => 'list']))->assertOk()->assertSee('Kenya Power')->assertDontSee('KenGen');
        $this->actingAs($this->supervisor)->get(route('pipeline.index'))->assertOk()->assertSee('Kenya Power')->assertSee('KenGen');
        $this->actingAs($this->headOfSales)->get(route('pipeline.review'))->assertOk()->assertSee('Needs reassignment');
        $this->actingAs($this->rm)->get(route('pipeline.review'))->assertForbidden();
        $this->actingAs($this->rm)->get(route('pipeline.show', $mine))->assertOk()->assertSee('Change stage');
        $this->actingAs($this->manager)->get(route('pipeline.show', $mine))->assertOk()->assertDontSee('Change stage');
        foreach ([$this->rm, $this->supervisor, $this->headOfSales, $this->manager, $this->headOfOps, $this->admin] as $user) {
            $this->actingAs($user)->get(route('approvals.index'))->assertOk();
            $this->actingAs($user)->get(route('execution.index'))->assertOk();
            $this->actingAs($user)->get(route('pipeline.my-day'))->assertOk();
        }
        $this->actingAs($this->admin)->get(route('admin.dashboard'))->assertOk()->assertSee('Sales Pipeline')->assertSee('Execution Pipeline')->assertSee('Finance Pipeline');

        // RMs no longer record collections themselves
        config(['services.collections.rm_records' => false]);
        $this->actingAs($this->rm)->get(route('rm.collections.create'))->assertForbidden();
        $this->actingAs($this->rm)->get(route('rm.dashboard'))->assertOk()->assertDontSee('Record a Collection');
    }

    public function test_a_lot_2_job_order_needs_a_value_and_its_collections_count_before_payment(): void
    {
        $hospital = GovernmentEntity::create(['name' => 'Mwai Kibaki Referral Hospital', 'level' => GovernmentEntity::LEVEL_INSTITUTION, 'type' => 'institution', 'assigned_rm_id' => $this->rm->id]);
        $o = $hospital->opportunities()->sole();
        $o->update(['stage' => SalesPipeline::CLOSING, 'lot' => 2]);
        $fields = ['type' => 'job_order', 'opportunity_id' => $o->id, 'items' => 'Infectious medical waste', 'location' => 'Othaya', 'site_contact' => 'Gideon 0724629641', 'reference' => '0044', 'reference_date' => today()->toDateString(), 'rm_comments' => 'Monthly collections agreed', 'planned_collections' => 6];

        $this->actingAs($this->salesAdmin)->post(route('approvals.store'), $fields)->assertSessionHasErrors('value');
        $this->actingAs($this->salesAdmin)->post(route('approvals.store'), [...$fields, 'value' => 3_864_000])->assertSessionHasNoErrors();
        $request = SalesRequest::sole();
        $this->actingAs($this->admin)->post(route('approvals.act', $request), ['action' => 'approve'])->assertSessionHasNoErrors(); // as the Head of Sales
        $job = JobOrder::sole();
        $this->assertSame($this->manager->id, $job->execution_manager_id); // proposed automatically
        $this->actingAs($this->manager)->get(route('execution.index'))->assertDontSee($job->number); // not accepted yet
        $this->actingAs($this->headOfOps)->post(route('execution.accept', $job))->assertSessionHasNoErrors();

        foreach (range(1, 5) as $i) {
            $this->actingAs($this->manager)->post(route('execution.collections.store', $job), [
                'category' => 'medical_waste', 'subcategory' => 'infectious', 'unit' => 'kg', 'quantity' => 40, 'collection_date' => today()->toDateString(),
                'contact_person_name' => 'Gideon', 'contact_person_number' => '0724629641',
            ])->assertSessionHasNoErrors();
        }

        $this->assertSame(5, $job->collections()->count());
        $this->assertSame(5, LsoLot::where('status', LsoLot::STATUS_PENDING)->count());
        $this->assertSame($hospital->id, $job->collections()->first()->institution_id);
        $this->get('/lso-execution?key=boss-key')->assertOk()->assertSee('5 of 6');
    }

    public function test_reports_are_reviewed_with_comments_the_rm_acknowledges(): void
    {
        $this->report(['needs_help' => '1', 'blocker' => 'Procurement officer on leave'])->assertSessionHasNoErrors();
        $report = ClientReport::sole();

        $this->actingAs($this->supervisor)->get(route('pipeline.review'))->assertOk()->assertSee('Procurement officer on leave')->assertSee('Needs help');
        $this->actingAs($this->supervisor)->post(route('reports.review', $report), ['comment' => 'Call the deputy instead'])->assertSessionHasNoErrors();
        $this->assertNotNull($report->fresh()->reviewed_at);

        $this->actingAs($this->rm)->get(route('pipeline.my-day'))->assertOk()->assertSee('Call the deputy instead');
        $this->actingAs($this->rm)->post(route('report-comments.acknowledge', $report->reviewComments()->sole()))->assertSessionHasNoErrors();
        $this->assertNotNull($report->reviewComments()->sole()->acknowledged_at);
    }

    public function test_the_demo_seeder_fills_every_stage_of_both_lots(): void
    {
        $this->seed(SalesExecutionDemoSeeder::class);
        $this->seed(SalesExecutionDemoSeeder::class); // safe to run again

        $this->assertSame([1, 1, 2, 5, 3], [
            User::where('role', User::ROLE_HEAD_OF_SALES)->where('email', 'like', '%@demo.amac-circular.local')->count(),
            User::where('role', User::ROLE_HEAD_OF_OPERATIONS)->where('email', 'like', '%@demo.amac-circular.local')->count(),
            User::where('role', User::ROLE_SUPERVISOR)->where('email', 'like', '%@demo.amac-circular.local')->count(),
            User::where('role', User::ROLE_RM)->where('email', 'like', '%@demo.amac-circular.local')->count(),
            User::where('role', User::ROLE_EXECUTION_MANAGER)->where('email', 'like', '%@demo.amac-circular.local')->count(),
        ]);
        foreach ([1, 2] as $lot) {
            $this->assertSame(array_keys(SalesPipeline::STAGES), Opportunity::open()->where('lot', $lot)->whereHas('stateCorporation', fn ($q) => $q->where('name', 'like', 'Demo %'))->pluck('stage')->unique()->sort(fn ($a, $b) => SalesPipeline::stageIndex($a) <=> SalesPipeline::stageIndex($b))->values()->all());
        }
        $this->assertSame(1, SalesRequest::count());
        $this->assertSame(2, JobOrder::where('number', 'like', 'JO-DEMO-%')->count());
    }

    public function test_a_stand_in_decides_while_the_supervisor_is_away(): void
    {
        $o = $this->client->opportunities()->sole();
        $this->actingAs($this->rm)->post(route('approvals.store'), ['type' => 'closing', 'opportunity_id' => $o->id, 'closing_type' => 'lost', 'reason' => 'Went to another provider', 'rm_comments' => 'Lost on price']);
        $request = SalesRequest::sole();
        $standIn = User::factory()->create(['role' => User::ROLE_SUPERVISOR, 'name' => 'Kadir Miriam', 'phone_number' => '254700001999']);

        $this->actingAs($standIn)->post(route('approvals.act', $request), ['action' => 'approve'])->assertSessionHasErrors('action');
        $this->actingAs($this->rm)->post(route('approvals.delegates.store'), ['user_id' => $this->supervisor->id, 'delegate_id' => $standIn->id, 'starts_on' => today()->toDateString(), 'ends_on' => today()->addWeek()->toDateString()])->assertForbidden();
        $this->actingAs($this->admin)->post(route('approvals.delegates.store'), ['user_id' => $this->supervisor->id, 'delegate_id' => $standIn->id, 'starts_on' => today()->toDateString(), 'ends_on' => today()->addWeek()->toDateString()])->assertSessionHasNoErrors();

        $this->actingAs($standIn)->get(route('approvals.index'))->assertOk()->assertSee('Kenya Power');
        $this->actingAs($standIn)->post(route('approvals.act', $request), ['action' => 'approve'])->assertSessionHasNoErrors();
        $this->assertSame('supervisor_approved', $request->fresh()->status);
        $this->assertStringStartsWith('Standing in for Allan Sifuna', $request->fresh()->steps->last()->comment);
    }

    public function test_a_recurring_job_order_starts_its_next_run_when_one_is_complete(): void
    {
        $job = JobOrder::create(['number' => 'JO-2026-0042', 'lot' => 2, 'stage' => 'collection_report', 'status' => 'in_progress', 'frequency' => 'Monthly', 'execution_manager_id' => $this->manager->id, 'accepted_at' => now(), 'rm_id' => $this->rm->id, 'stage_changed_at' => now()]);

        $this->actingAs($this->manager)->post(route('execution.next-run', $job))->assertSessionHasErrors('run');
        $job->update(['stage' => 'finance_handoff', 'status' => 'completed']);
        $this->actingAs($this->manager)->post(route('execution.next-run', $job))->assertRedirect();

        $run = JobOrder::where('parent_id', $job->id)->sole();
        $this->assertSame(['JO-2026-0042-R2', 2, 'received', 'in_progress', $this->manager->id], [$run->number, $run->run, $run->stage, $run->status, $run->execution_manager_id]);
        $this->actingAs($this->manager)->get(route('execution.show', $run))->assertOk()->assertSee('Run 2')->assertSee('JO-2026-0042');
    }

    public function test_contacts_from_earlier_reports_are_suggested_not_saved(): void
    {
        ClientReport::create(['state_corporation_id' => $this->client->id, 'report_date' => '2026-11-01', 'engagement_type' => 'Phone call', 'outcome' => 'Old report', 'current_stage' => 'Meeting held', 'contact_person' => 'Peter Kamau', 'contact_person_phone' => '0722000111']);

        $this->actingAs($this->rm)->get(route('rm.clients.reports.index', $this->client))->assertOk()->assertSee('From earlier reports')->assertSee('Peter Kamau');
        $this->assertSame(0, Contact::count());
    }

    public function test_qualified_opportunities_show_as_the_pipeline_just_before_execution(): void
    {
        $o = $this->client->opportunities()->sole();
        $o->update(['lot' => 1, 'stage' => SalesPipeline::PROPOSAL]);
        $this->assertFalse($o->fresh()->isQualified());

        $this->move($this->rm, $o, SalesPipeline::NEGOTIATION)->assertSessionHasNoErrors();
        $this->assertTrue($o->fresh()->isQualified());

        // The execution dashboard counts them but no longer lists them (2026-12-07); the sales dashboard does
        $flow = $this->get('/lso-execution?key=boss-key')->assertOk()->assertDontSee('Qualified business opportunities')->assertDontSee('Job Order Approvals')->viewData('flow');
        $this->get('/sales-dashboard?key=boss-key')->assertOk()->assertSee('Qualified business opportunities')->assertSee('Kenya Power');
        $this->assertSame(['contact' => 0, 'qualified' => 1, 'opportunity' => 0, 'handover' => 0, 'execution' => 0, 'finance' => 0], collect($flow['steps'])->pluck('count', 'key')->all());
        $this->assertSame('Negotiating terms', $flow['qualified']->sole()['readiness']);

        $this->get('/sales-dashboard?key=boss-key')->assertOk()->assertSee('Client qualified');
        $this->actingAs($this->headOfSales)->get(route('pipeline.index', ['flag' => 'qualified', 'view' => 'list']))->assertOk()->assertSee('Kenya Power');
    }

    public function test_an_rm_asks_the_sales_admin_who_fills_the_job_order_and_the_head_of_execution_accepts_it(): void
    {
        $other = User::factory()->create(['role' => User::ROLE_EXECUTION_MANAGER, 'name' => 'Joy Gathoni', 'phone_number' => '254700001998']);
        JobOrder::create(['number' => 'JO-2026-0100', 'lot' => 1, 'stage' => 'assessment', 'status' => 'in_progress', 'execution_manager_id' => $this->manager->id, 'accepted_at' => now(), 'stage_changed_at' => now()]);

        // The RM can no longer open the form: they ask the Sales Admin, for their own clients only
        $this->actingAs($this->rm)->get(route('job-orders.index'))->assertOk()->assertSee('Kenya Power')->assertSee('Ask the Sales Admin for a job order')->assertDontSee('Open the Job Order Form');
        $this->actingAs($this->rm)->post(route('job-orders.start'), ['client' => 'sc-'.$this->client->id, 'lot' => 2])->assertForbidden();
        $ask = ['client' => 'sc-'.$this->client->id, 'lot' => 2, 'note' => 'Service order KPLC/SO/9 signed: transformer oil and e-waste at Ruaraka',
            'attachments' => [UploadedFile::fake()->create('service-order.pdf', 10)]];
        $this->actingAs($this->otherRm)->post(route('job-orders.ask'), $ask)->assertForbidden();
        $this->actingAs($this->rm)->post(route('job-orders.ask'), $ask)->assertSessionHasNoErrors();
        $this->actingAs($this->rm)->post(route('job-orders.ask'), $ask)->assertSessionHasErrors('client'); // already asked
        $jobOrderAsk = JobOrderAsk::sole();
        $this->actingAs($this->rm)->get(route('job-orders.index'))->assertSee('Your requests to the Sales Admin')->assertSee('Waiting for the Sales Admin');

        // The Sales Admin sees it, with the RM's note and documents, and fills the job order from it
        $this->actingAs($this->salesAdmin)->get(route('job-orders.index'))->assertOk()->assertSee('Requests from RMs')->assertSee('transformer oil')->assertSee('service-order.pdf');
        $this->actingAs($this->salesAdmin)->get(route('job-orders.asks.attachment', [$jobOrderAsk, 0]))->assertOk();
        $this->actingAs($this->otherRm)->get(route('job-orders.asks.attachment', [$jobOrderAsk, 0]))->assertForbidden();
        $this->actingAs($this->salesAdmin)->post(route('job-orders.start'), ['client' => 'sc-'.$this->client->id, 'lot' => 2, 'ask' => $jobOrderAsk->id])
            ->assertRedirect(route('approvals.create', ['type' => 'job_order', 'opportunity' => $this->client->opportunities()->sole()->id, 'ask' => $jobOrderAsk->id]));
        $o = $this->client->opportunities()->sole();
        $this->assertSame([2, SalesPipeline::PROSPECTING], [$o->lot, $o->stage]); // no need to reach Closing first

        $this->actingAs($this->salesAdmin)->get(route('approvals.create', ['type' => 'job_order', 'opportunity' => $o->id, 'ask' => $jobOrderAsk->id]))->assertOk()
            ->assertSee('Grace Wambui asked for this job order')->assertSee('name="attachments[]"', false)->assertDontSee('LSO document');
        $this->actingAs($this->salesAdmin)->post(route('approvals.store'), [
            'type' => 'job_order', 'opportunity_id' => $o->id, 'ask_id' => $jobOrderAsk->id, 'items' => 'Transformer oil and e-waste', 'location' => 'Ruaraka depot', 'site_contact' => 'Peter 0722000111',
            'value' => 500_000, 'reference' => 'KPLC/SO/9', 'reference_date' => today()->toDateString(), 'rm_comments' => 'Service order signed',
            'attachments' => [UploadedFile::fake()->create('order.pdf', 10), UploadedFile::fake()->create('items.xlsx', 10)],
        ])->assertSessionHasNoErrors();
        $request = SalesRequest::sole();
        $this->assertSame(['filled', $request->id, $this->salesAdmin->id], [$jobOrderAsk->fresh()->status, $jobOrderAsk->fresh()->sales_request_id, $jobOrderAsk->fresh()->handled_by]);
        $this->actingAs($this->rm)->get(route('job-orders.index'))->assertSee('filled in by Josephine Sales Admin');
        $this->assertSame(['order.pdf', 'items.xlsx'], array_column($request->data['attachments'], 'name'));
        $this->actingAs($this->rm)->get(route('approvals.attachment', [$request, 1]))->assertOk();

        $this->actingAs($this->headOfSales)->post(route('approvals.act', $request), ['action' => 'approve'])->assertSessionHasNoErrors();

        // Proposed to the Execution Manager with fewer open job orders; the Head of Execution approves and assigns it in one go
        $job = JobOrder::where('sales_request_id', $request->id)->sole();
        $this->assertSame([$other->id, null], [$job->execution_manager_id, $job->accepted_at]);
        $this->actingAs($other)->get(route('execution.index'))->assertOk()->assertDontSee($job->number);
        $this->actingAs($this->headOfOps)->get(route('execution.index'))->assertOk()->assertSee('Waiting for your approval')->assertSee($job->number);
        $this->actingAs($this->rm)->get(route('job-orders.index'))->assertSee('Waiting for the Head of Execution');
        $this->actingAs($this->headOfOps)->post(route('execution.accept', $job), ['execution_manager_id' => $this->manager->id])->assertSessionHasNoErrors();
        $job->refresh();
        $this->assertSame([$this->manager->id, $this->headOfOps->id], [$job->execution_manager_id, $job->accepted_by]);
        $this->actingAs($this->manager)->get(route('execution.index'))->assertOk()->assertSee($job->number);
    }

    public function test_cancelling_a_job_order_needs_the_supervisor_and_the_head_of_sales(): void
    {
        $o = $this->client->opportunities()->sole();
        $o->update(['lot' => 2]);
        $o->moveTo(['stage' => SalesPipeline::CLOSING, 'outcome' => SalesPipeline::WON], 'approval', 'Won');
        $job = JobOrder::create(['number' => 'JO-2026-0200', 'opportunity_id' => $o->id, 'state_corporation_id' => $this->client->id, 'lot' => 2, 'rm_id' => $this->rm->id, 'stage' => 'collection', 'status' => 'in_progress', 'execution_manager_id' => $this->manager->id, 'accepted_at' => now(), 'stage_changed_at' => now()]);

        $this->actingAs($this->manager)->post(route('execution.status', $job), ['status' => 'cancelled', 'reason' => 'Client changed their mind'])->assertSessionHasErrors('status');
        $this->actingAs($this->otherRm)->post(route('execution.cancel', $job), ['reason' => 'Not my job order at all'])->assertForbidden();
        $this->actingAs($this->rm)->post(route('execution.cancel', $job), ['reason' => 'The client withdrew the service order'])->assertRedirect();
        $this->actingAs($this->rm)->post(route('execution.cancel', $job), ['reason' => 'The client withdrew the service order'])->assertSessionHasErrors('reason');

        $request = SalesRequest::sole();
        $this->assertSame(['job_order_cancel', 'submitted'], [$request->type, $request->status]);
        $this->assertSame('in_progress', $job->fresh()->status);
        $this->actingAs($this->supervisor)->post(route('approvals.act', $request), ['action' => 'approve']);
        $this->assertSame('in_progress', $job->fresh()->status);
        $this->actingAs($this->headOfSales)->post(route('approvals.act', $request), ['action' => 'approve'])->assertSessionHasNoErrors();

        $this->assertSame('cancelled', $job->fresh()->status);
        $this->assertSame([null, SalesPipeline::CLOSING], [$o->fresh()->outcome, $o->fresh()->stage]);
    }

    public function test_the_head_of_operations_approves_or_rejects_job_orders_from_their_queue(): void
    {
        $o = $this->client->opportunities()->sole();
        $o->update(['lot' => 2]);
        $this->actingAs($this->salesAdmin)->post(route('approvals.store'), [
            'type' => 'job_order', 'opportunity_id' => $o->id, 'items' => 'E-waste', 'location' => 'Ruaraka depot', 'site_contact' => 'Peter 0722000111',
            'value' => 250_000, 'reference' => 'KPLC/SO/10', 'reference_date' => today()->toDateString(), 'rm_comments' => 'Service order signed',
        ])->assertSessionHasNoErrors();
        $request = SalesRequest::sole();
        $this->actingAs($this->headOfSales)->post(route('approvals.act', $request), ['action' => 'approve'])->assertSessionHasNoErrors();
        $job = JobOrder::sole();

        // The queue and its figures are on the Head of Execution' landing page and the execution dashboard
        $approvals = $this->actingAs($this->headOfOps)->get(route('admin.dashboard'))->assertOk()
            ->assertSee('Job Order Approvals')->assertSee('Waiting for your approval')->assertSee($job->number)->viewData('approvals');
        $this->assertSame([1, 0, 0, 0], [$approvals['pending'], $approvals['approved'], $approvals['rejected'], $approvals['plans']]);
        $this->actingAs($this->headOfOps)->get(route('lso-execution.index'))->assertOk()->assertSee('Job Order Approvals')->assertDontSee('Qualified business opportunities');
        $this->assertNull($this->actingAs($this->manager)->get(route('admin.dashboard'))->assertOk()->viewData('approvals'));

        // Rejecting needs the Head of Execution and a reason, and sends it back to the Head of Sales
        $this->actingAs($this->manager)->post(route('execution.reject', $job), ['reason' => 'Not for me to decide'])->assertForbidden();
        $this->actingAs($this->headOfOps)->post(route('execution.reject', $job), ['reason' => 'no'])->assertSessionHasErrors('reason');
        $this->actingAs($this->headOfOps)->post(route('execution.reject', $job), ['reason' => 'Site contact and quantities are missing'])->assertSessionHasNoErrors();

        $job->refresh();
        $this->assertSame(['returned_to_sales', 'Site contact and quantities are missing', null, null], [$job->status, $job->status_reason, $job->execution_manager_id, $job->accepted_at]);
        $this->assertSame('supervisor_approved', $request->fresh()->status);
        $this->assertSame([SalesPipeline::CLOSING, null], [$o->fresh()->stage, $o->fresh()->outcome]);
        $this->assertTrue(app(ApprovalService::class)->canAct($this->headOfSales, $request->fresh()));
        $this->actingAs($this->headOfSales)->get(route('approvals.show', $request))->assertOk()->assertSee('Site contact and quantities are missing');
        $this->actingAs($this->headOfOps)->post(route('execution.accept', $job))->assertSessionHasErrors('execution_manager_id');
        $approvals = $this->actingAs($this->headOfOps)->get(route('admin.dashboard'))->viewData('approvals');
        $this->assertSame([0, 0, 1], [$approvals['pending'], $approvals['approved'], $approvals['rejected']]);

        // Approved again by the Head of Sales: the same job order comes back to the queue
        $this->actingAs($this->headOfSales)->post(route('approvals.act', $request), ['action' => 'approve'])->assertSessionHasNoErrors();
        $this->assertSame(1, JobOrder::count());
        $job->refresh();
        $this->assertSame(['in_progress', null, $this->manager->id], [$job->status, $job->status_reason, $job->execution_manager_id]);

        // Approving assigns the Execution Manager automatically
        $this->actingAs($this->headOfOps)->post(route('execution.accept', $job))->assertSessionHasNoErrors();
        $job->refresh();
        $this->assertSame([$this->manager->id, $this->headOfOps->id], [$job->execution_manager_id, $job->accepted_by]);
        $this->actingAs($this->headOfOps)->post(route('execution.reject', $job), ['reason' => 'Too late to reject this'])->assertSessionHasErrors('reason');

        $job->executionPlan()->create(['start_date' => today(), 'end_date' => today()->addWeek(), 'submitted_by' => $this->manager->id, 'submitted_at' => now()]);
        $approvals = $this->actingAs($this->headOfOps)->get(route('admin.dashboard'))->assertSee('No job order is waiting for your approval.')->viewData('approvals');
        $this->assertSame([0, 1, 0, 1, 1], [$approvals['pending'], $approvals['approved'], $approvals['rejected'], $approvals['plans'], $approvals['plans_to_review']]);
    }

    public function test_the_sales_admin_fills_a_job_order_for_the_head_of_sales_then_head_of_execution_and_execution_admin(): void
    {
        $o = $this->client->opportunities()->sole();
        $o->update(['lot' => 2]);
        $fields = ['items' => 'E-waste', 'location' => 'Ruaraka depot', 'site_contact' => 'Peter 0722000111', 'value' => 250_000,
            'reference' => 'KPLC/SO/10', 'reference_date' => today()->toDateString(), 'rm_comments' => 'Service order signed'];

        // The Sales Admin fills it: straight to the Head of Sales, counted for the client's RM
        $this->assertSame('approvals.index', $this->salesAdmin->homeRouteName());
        $this->actingAs($this->salesAdmin)->post(route('approvals.store'), ['type' => 'job_order', 'opportunity_id' => $o->id, ...$fields])->assertSessionHasNoErrors();
        $request = SalesRequest::sole();
        $this->assertSame(['supervisor_approved', $this->rm->id], [$request->status, $request->rm_id]);
        $this->assertStringContainsString('Filled in by Josephine Sales Admin for Grace Wambui', $request->steps()->first()->comment);
        $this->actingAs($this->salesAdmin)->post(route('approvals.act', $request), ['action' => 'approve'])->assertSessionHasErrors('action');

        // Returned by the Head of Sales: back to the Sales Admin, who sends it again
        $this->actingAs($this->headOfSales)->post(route('approvals.act', $request), ['action' => 'return', 'comment' => 'Attach the service order'])->assertSessionHasNoErrors();
        $this->assertSame('returned', $request->fresh()->status);
        $this->actingAs($this->rm)->put(route('approvals.resubmit', $request), [...$fields, 'rm_comments' => 'Service order attached now'])->assertSessionHasErrors('action');
        $this->actingAs($this->salesAdmin)->put(route('approvals.resubmit', $request), [...$fields, 'rm_comments' => 'Service order attached now'])->assertSessionHasNoErrors();
        $this->assertSame('supervisor_approved', $request->fresh()->status);

        // The Head of Sales approves: the job order waits for the Head of Execution
        $this->actingAs($this->headOfSales)->post(route('approvals.act', $request), ['action' => 'approve'])->assertSessionHasNoErrors();
        $job = JobOrder::sole();
        $this->actingAs($this->rm)->get(route('job-orders.index'))->assertSee('Waiting for the Head of Execution');

        // Until the Head of Execution approves, the proposed Execution Manager is not shown as holding it
        $this->assertSame($this->manager->id, $job->execution_manager_id);
        $this->actingAs($this->executionAdmin)->get(route('execution.show', $job))->assertOk()
            ->assertSee('With the Head of Execution to approve')->assertDontSee($this->manager->name);

        // Only the Head of Execution approves; the Execution Admin cannot assign it before that
        $this->actingAs($this->executionAdmin)->post(route('execution.approve', $job))->assertForbidden();
        $this->actingAs($this->executionAdmin)->post(route('execution.accept', $job), ['execution_manager_id' => $this->manager->id])->assertSessionHasErrors('execution_manager_id');
        $this->actingAs($this->headOfOps)->post(route('execution.approve', $job))->assertSessionHasNoErrors();
        $job->refresh();
        $this->assertSame([$this->headOfOps->id, null], [$job->execution_approved_by, $job->accepted_at]);
        $this->actingAs($this->rm)->get(route('job-orders.index'))->assertSee('With the Execution Admin to assign');

        // The Execution Admin assigns the Execution Manager, and it goes into execution
        $this->actingAs($this->executionAdmin)->get(route('admin.dashboard'))->assertOk()->assertSee('Waiting for you to assign')->assertSee($job->number)->assertDontSee('Waiting for your approval');
        $this->actingAs($this->executionAdmin)->get(route('execution.index'))->assertOk()->assertSee('Waiting to be assigned')->assertSee($job->number);
        $this->actingAs($this->executionAdmin)->post(route('execution.accept', $job), ['execution_manager_id' => $this->manager->id])->assertSessionHasNoErrors();
        $job->refresh();
        $this->assertSame([$this->manager->id, $this->executionAdmin->id], [$job->execution_manager_id, $job->accepted_by]);
        $this->actingAs($this->manager)->get(route('execution.index'))->assertOk()->assertSee($job->number);

        // The new roles can be given to accounts, under their names
        $this->assertSame(['Sales Admin', 'Execution Admin', 'Head of Execution'], [$this->salesAdmin->roleLabel(), $this->executionAdmin->roleLabel(), $this->headOfOps->roleLabel()]);
        $this->actingAs($this->admin)->get(route('admin.users.create'))->assertOk()->assertSee('value="sales_admin"', false)->assertSee('value="execution_admin"', false);
    }

    public function test_sales_and_execution_leads_open_the_documents_the_sales_admin_filed(): void
    {
        $o = $this->client->opportunities()->sole();
        $o->update(['lot' => 1]);
        $this->actingAs($this->rm)->post(route('job-orders.ask'), ['client' => 'sc-'.$this->client->id, 'lot' => 1, 'note' => 'LSO issued for the old vehicles at Ruaraka',
            'attachments' => [UploadedFile::fake()->create('award-letter.pdf', 10)]])->assertSessionHasNoErrors();
        $ask = JobOrderAsk::sole();
        $this->actingAs($this->salesAdmin)->post(route('approvals.store'), [
            'type' => 'job_order', 'opportunity_id' => $o->id, 'ask_id' => $ask->id, 'items' => 'Two old vehicles', 'location' => 'Ruaraka depot', 'site_contact' => 'Peter 0722000111',
            'reference' => 'LSO/KPLC/7', 'reference_date' => today()->toDateString(), 'rm_comments' => 'LSO received from the client',
            'lso_amount' => 750_000, 'lso_document' => UploadedFile::fake()->create('lso-kplc.pdf', 20, 'application/pdf'),
            'attachments' => [UploadedFile::fake()->create('items.xlsx', 10)],
        ])->assertSessionHasNoErrors();
        $request = SalesRequest::sole();

        // Head of Sales (deciding it), Sales Admin, Head of Execution and Execution Admin: the form, its files, the LSO and the RM's documents
        foreach ([$this->headOfSales, $this->salesAdmin, $this->headOfOps, $this->executionAdmin] as $user) {
            $this->actingAs($user)->get(route('approvals.show', $request))->assertOk()->assertSee('lso-kplc.pdf')->assertSee('KES 750,000')->assertSee('items.xlsx')->assertSee('award-letter.pdf');
            $this->actingAs($user)->get(route('approvals.lso-document', $request))->assertOk();
            $this->actingAs($user)->get(route('approvals.attachment', [$request, 0]))->assertOk();
            $this->actingAs($user)->get(route('job-orders.asks.attachment', [$ask, 0]))->assertOk();
        }
        $this->actingAs($this->otherRm)->get(route('approvals.show', $request))->assertForbidden();
        $this->actingAs($this->otherRm)->get(route('approvals.lso-document', $request))->assertForbidden();
        $this->actingAs($this->otherRm)->get(route('job-orders.asks.attachment', [$ask, 0]))->assertForbidden();

        // Once approved, the job order lists them, and the recorded LSO opens for the Head of Sales too
        $this->actingAs($this->headOfSales)->post(route('approvals.act', $request), ['action' => 'approve'])->assertSessionHasNoErrors();
        $job = JobOrder::where('sales_request_id', $request->id)->sole();
        $this->actingAs($this->executionAdmin)->get(route('execution.show', $job))->assertOk()->assertSee('Documents from sales')->assertSee('LSO: lso-kplc.pdf')->assertSee('items.xlsx');
        $this->actingAs($this->headOfSales)->get(route('lso.document.show', $job->lso_id))->assertOk();
    }

    public function test_the_senior_finance_officer_sees_sales_and_execution_but_changes_nothing(): void
    {
        $finance = User::factory()->create(['role' => User::ROLE_FINANCE_OFFICER, 'name' => 'Irene Finance', 'phone_number' => '254700009999']);
        $o = $this->client->opportunities()->sole();
        $o->update(['lot' => 1]);
        $this->actingAs($this->rm)->post(route('job-orders.ask'), ['client' => 'sc-'.$this->client->id, 'lot' => 1, 'note' => 'LSO issued for the old vehicles at Ruaraka',
            'attachments' => [UploadedFile::fake()->create('award-letter.pdf', 10)]])->assertSessionHasNoErrors();
        $ask = JobOrderAsk::sole();
        $this->actingAs($this->salesAdmin)->post(route('approvals.store'), [
            'type' => 'job_order', 'opportunity_id' => $o->id, 'ask_id' => $ask->id, 'items' => 'Two old vehicles', 'location' => 'Ruaraka depot', 'site_contact' => 'Peter 0722000111',
            'reference' => 'LSO/KPLC/7', 'reference_date' => today()->toDateString(), 'rm_comments' => 'LSO received from the client',
            'lso_amount' => 750_000, 'lso_document' => UploadedFile::fake()->create('lso-kplc.pdf', 20, 'application/pdf'),
            'attachments' => [UploadedFile::fake()->create('items.xlsx', 10)],
        ])->assertSessionHasNoErrors();
        $request = SalesRequest::sole();

        // Sales: the pipeline, the opportunity, job orders, approvals and their documents
        $this->assertSame(['lso-execution.index', 'Senior Finance Officer'], [$finance->homeRouteName(), $finance->roleLabel()]);
        $this->actingAs($finance)->get(route('pipeline.index'))->assertOk()->assertSee('Kenya Power');
        $this->actingAs($finance)->get(route('pipeline.show', $o))->assertOk();
        $this->actingAs($finance)->get(route('job-orders.index'))->assertOk()->assertSee('Kenya Power')->assertDontSee('Fill in the job order')->assertDontSee('Ask the Sales Admin');
        $this->actingAs($finance)->get(route('approvals.index'))->assertOk()->assertSee('Kenya Power');
        $this->actingAs($finance)->get(route('approvals.show', $request))->assertOk()->assertSee('lso-kplc.pdf')->assertDontSee('name="action"', false);
        $this->actingAs($finance)->get(route('approvals.lso-document', $request))->assertOk();
        $this->actingAs($finance)->get(route('approvals.attachment', [$request, 0]))->assertOk();
        $this->actingAs($finance)->get(route('job-orders.asks.attachment', [$ask, 0]))->assertOk();
        $this->actingAs($finance)->get(route('sales.dashboard'))->assertOk();

        // But decides nothing in sales
        $this->actingAs($finance)->post(route('approvals.act', $request), ['action' => 'approve'])->assertSessionHasErrors('action');
        $this->actingAs($finance)->post(route('pipeline.move', $o), ['stage' => SalesPipeline::CLOSING])->assertForbidden();
        $this->actingAs($finance)->post(route('job-orders.start'), ['client' => 'sc-'.$this->client->id, 'lot' => 1])->assertForbidden();
        $this->assertSame('supervisor_approved', $request->fresh()->status);

        // Execution: every job order, its documents and the dashboard, read only
        $this->actingAs($this->headOfSales)->post(route('approvals.act', $request), ['action' => 'approve'])->assertSessionHasNoErrors();
        $job = JobOrder::where('sales_request_id', $request->id)->sole();
        $this->actingAs($finance)->get(route('execution.index'))->assertOk()->assertSee($job->number);
        $this->actingAs($finance)->get(route('execution.show', $job))->assertOk()->assertSee('Documents from sales')->assertDontSee(route('execution.approve', $job));
        $this->actingAs($finance)->get(route('lso.document.show', $job->lso_id))->assertOk();
        $this->actingAs($finance)->get(route('lso-execution.index'))->assertOk();
        $this->actingAs($finance)->post(route('execution.approve', $job))->assertForbidden();
        $this->actingAs($this->headOfOps)->post(route('execution.approve', $job))->assertSessionHasNoErrors();
        $this->actingAs($finance)->post(route('execution.assign', $job), ['execution_manager_id' => $this->manager->id])->assertForbidden();
        $this->assertNull($job->fresh()->accepted_at);

        // No admin area or requisitions
        $this->actingAs($finance)->get(route('admin.dashboard'))->assertForbidden();
        $this->actingAs($finance)->get(route('admin.users'))->assertForbidden();
        $this->actingAs($finance)->get(route('requisitions.mine'))->assertForbidden();
    }

    public function test_the_head_of_sales_returns_a_job_order_execution_sent_back_or_rejects_it_for_good(): void
    {
        $o = $this->client->opportunities()->sole();
        $o->update(['lot' => 2]);
        $fields = ['items' => 'E-waste', 'location' => 'Ruaraka depot', 'site_contact' => 'Peter 0722000111', 'value' => 250_000,
            'reference' => 'KPLC/SO/10', 'reference_date' => today()->toDateString(), 'rm_comments' => 'Service order signed'];
        $this->actingAs($this->salesAdmin)->post(route('approvals.store'), ['type' => 'job_order', 'opportunity_id' => $o->id, ...$fields])->assertSessionHasNoErrors();
        $request = SalesRequest::sole();
        $this->actingAs($this->headOfSales)->post(route('approvals.act', $request), ['action' => 'approve'])->assertSessionHasNoErrors();
        $job = JobOrder::sole();
        $this->actingAs($this->headOfOps)->post(route('execution.reject', $job), ['reason' => 'Two references for the same lot'])->assertSessionHasNoErrors();

        // Back with the Head of Sales, who is told what each button does
        $this->actingAs($this->headOfSales)->get(route('approvals.show', $request))->assertOk()
            ->assertSee('sent job order '.$job->number.' back: Two references for the same lot')->assertSee('closes it for good');

        // Return: the Sales Admin corrects it, the Head of Sales approves, and the same job order is back with the Head of Execution
        $this->actingAs($this->headOfSales)->post(route('approvals.act', $request), ['action' => 'return', 'comment' => 'Fix the reference'])->assertSessionHasNoErrors();
        $this->assertSame(['returned', 'returned_to_sales'], [$request->fresh()->status, $job->fresh()->status]);
        $this->actingAs($this->salesAdmin)->put(route('approvals.resubmit', $request), [...$fields, 'reference' => 'KPLC/SO/11'])->assertSessionHasNoErrors();
        $this->actingAs($this->headOfSales)->post(route('approvals.act', $request), ['action' => 'approve'])->assertSessionHasNoErrors();
        $this->assertSame(1, JobOrder::count());
        $this->assertSame(['in_progress', 1], [$job->fresh()->status, JobOrder::awaitingApproval()->count()]);

        // Sent back again and rejected by the Head of Sales: closed, so it leaves execution's lists
        $this->actingAs($this->headOfOps)->post(route('execution.reject', $job), ['reason' => 'Still two references'])->assertSessionHasNoErrors();
        $this->actingAs($this->headOfSales)->post(route('approvals.act', $request), ['action' => 'reject', 'comment' => 'Client withdrew'])->assertSessionHasNoErrors();
        $job->refresh();
        $this->assertSame(['rejected', 'cancelled'], [$request->fresh()->status, $job->status]);
        $this->assertStringContainsString('Client withdrew', $job->status_reason);
        $approvals = $this->actingAs($this->executionAdmin)->get(route('admin.dashboard'))->assertOk()->viewData('approvals');
        $this->assertSame([0, 0], [$approvals['pending'], $approvals['rejected']]);
        $this->actingAs($this->executionAdmin)->get(route('execution.index', ['status' => 'returned_to_sales']))->assertOk()->assertDontSee($job->number);
    }

    public function test_the_sales_admin_declines_an_ask_with_a_reason_the_rm_sees(): void
    {
        $this->actingAs($this->rm)->post(route('job-orders.ask'), ['client' => 'sc-'.$this->client->id, 'lot' => 1, 'note' => 'They want the old cars collected'])->assertSessionHasNoErrors();
        $ask = JobOrderAsk::sole();

        $this->actingAs($this->rm)->post(route('job-orders.asks.decline', $ask), ['reason' => 'No LSO yet'])->assertForbidden();
        $this->actingAs($this->salesAdmin)->post(route('job-orders.asks.decline', $ask), ['reason' => 'no'])->assertSessionHasErrors('reason');
        $this->actingAs($this->salesAdmin)->post(route('job-orders.asks.decline', $ask), ['reason' => 'No LSO yet: send it when the client issues it'])->assertSessionHasNoErrors();

        $this->assertSame(['declined', $this->salesAdmin->id], [$ask->fresh()->status, $ask->fresh()->handled_by]);
        $this->actingAs($this->rm)->get(route('job-orders.index'))->assertSee('No LSO yet: send it when the client issues it');
        $this->actingAs($this->salesAdmin)->get(route('job-orders.index'))->assertSee('No RM is waiting for a job order.');
        // Declined, so the RM can ask again
        $this->actingAs($this->rm)->post(route('job-orders.ask'), ['client' => 'sc-'.$this->client->id, 'lot' => 1, 'note' => 'The LSO is attached now'])->assertSessionHasNoErrors();
    }

    public function test_an_admin_makes_the_head_of_sales_acting_supervisor_for_every_rm(): void
    {
        $this->supervisor->update(['is_active' => false]); // supervisors deactivated (2026-12-07)
        $pages = ['admin.requisitions.index', 'admin.lsos.index', 'admin.lso-lots.index', 'admin.users', 'admin.assign-rms', 'admin.rm-performance', 'admin.audit-log'];
        foreach ($pages as $page) {
            $this->actingAs($this->headOfSales)->get(route($page))->assertForbidden();
        }

        // The admin switches it on in Team Accounts; the Head of Sales keeps their role
        $this->actingAs($this->admin)->get(route('admin.users.edit', $this->headOfSales))->assertOk()->assertSee('Acting supervisor for all RMs');
        $this->actingAs($this->admin)->put(route('admin.users.update', $this->headOfSales), [
            'name' => $this->headOfSales->name, 'email' => $this->headOfSales->email, 'phone_number' => $this->headOfSales->phone_number,
            'role' => User::ROLE_HEAD_OF_SALES, 'acting_supervisor' => '1',
        ])->assertSessionHasNoErrors();
        $kenneth = $this->headOfSales->fresh();
        $this->assertTrue($kenneth->isActingSupervisor());
        $this->assertTrue($kenneth->isHeadOfSales());

        // Every supervisor page, for every RM
        foreach ($pages as $page) {
            $this->actingAs($kenneth)->get(route($page))->assertOk();
        }
        $this->actingAs($kenneth)->get(route('admin.users'))->assertSee('Grace Wambui')->assertSee('Zamar Muthoni')->assertDontSee('Oscar Head of Ops');
        $this->assertContains('Team Accounts', array_column($kenneth->navLinks(), 'label'));

        // Confirms an RM's LSO payment, approves requisitions
        $lso = Lso::create(['reference_number' => 'LSO-ACT-1', 'user_id' => $this->rm->id, 'customer_name' => 'Kenya Power', 'original_amount_minor' => 100_000_000,
            'issue_date' => now(), 'document_path' => 'lso-documents/fake.pdf', 'document_original_filename' => 'fake.pdf', 'document_mime' => 'application/pdf', 'created_by' => $this->rm->id]);
        $payment = LsoPayment::create(['lso_id' => $lso->id, 'amount_minor' => 20_000_000, 'collected_at' => now(), 'status' => LsoPayment::STATUS_RECORDED, 'recorded_by' => $this->rm->id]);
        $this->actingAs($kenneth)->post(route('admin.lso-payments.confirm', $payment))->assertRedirect();
        $this->assertSame(LsoPayment::STATUS_CONFIRMED, $payment->fresh()->status);
        $this->assertTrue($kenneth->canApproveRequisitions());

        // Manages RMs only: deactivates an RM, adds an RM (on no supervisor's team), cannot edit other staff
        $this->actingAs($kenneth)->post(route('admin.users.toggle', $this->otherRm))->assertRedirect();
        $this->assertFalse($this->otherRm->fresh()->is_active);
        $this->actingAs($kenneth)->get(route('admin.users.edit', $this->headOfOps))->assertForbidden();
        $this->actingAs($kenneth)->post(route('admin.users.store'), ['name' => 'New RM', 'email' => 'new.rm@example.com', 'phone_number' => '0711222333', 'password' => 'Secret123!', 'role' => User::ROLE_ADMIN])->assertSessionHasNoErrors();
        $this->assertSame([User::ROLE_RM, null], [User::where('email', 'new.rm@example.com')->sole()->role, User::where('email', 'new.rm@example.com')->sole()->supervisor_id]);

        // Switched off when new supervisors are appointed
        $this->actingAs($this->admin)->put(route('admin.users.update', $kenneth), [
            'name' => $kenneth->name, 'email' => $kenneth->email, 'phone_number' => $kenneth->phone_number, 'role' => User::ROLE_HEAD_OF_SALES,
        ])->assertSessionHasNoErrors();
        $this->actingAs($kenneth->fresh())->get(route('admin.users'))->assertForbidden();
    }
}
