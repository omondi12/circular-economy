<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\ClientReport;
use App\Models\GovernmentEntity;
use App\Models\JobOrder;
use App\Models\StateCorporation;
use App\Models\SupervisorCounty;
use App\Models\User;
use App\Support\SalesPipeline;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Agent 360 (the RM register shared with Adam AHB Souq) reads Westport's RMs and their assigned clients, and
 * creates / blocks their logins through /api/agent360/v1 behind a server-to-server key.
 */
class Agent360ApiTest extends TestCase
{
    use RefreshDatabase;

    private array $headers = ['Authorization' => 'Bearer test-key-123'];

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.agent360.key' => 'test-key-123']);
    }

    private function makeRm(array $attributes = []): User
    {
        return User::factory()->create(['role' => User::ROLE_RM, 'phone_number' => '254700000301', 'is_active' => true, ...$attributes]);
    }

    public function test_the_api_is_off_without_a_key_and_refuses_a_wrong_key(): void
    {
        $this->getJson('/api/agent360/v1/agents', ['Authorization' => 'Bearer wrong'])->assertUnauthorized();

        config(['services.agent360.key' => '']);
        $this->getJson('/api/agent360/v1/agents', $this->headers)->assertNotFound();
    }

    public function test_it_lists_rms_and_supervisors_but_not_admins_or_demo_accounts(): void
    {
        $supervisor = User::factory()->create(['role' => User::ROLE_SUPERVISOR, 'phone_number' => '254700000201', 'name' => 'Ann Supervisor']);
        $rm = $this->makeRm(['name' => 'Grace Wambui', 'supervisor_id' => $supervisor->id]);
        User::factory()->create(['role' => User::ROLE_ADMIN, 'phone_number' => '254700000401']);
        User::factory()->create(['role' => User::ROLE_RM, 'phone_number' => '254700000501', 'email' => 'rm@demo.amac-circular.local']);

        $this->getJson('/api/agent360/v1/agents', $this->headers)->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.1.id', (string) $rm->id)
            ->assertJsonPath('data.1.phone', '254700000301')
            ->assertJsonPath('data.1.role', User::ROLE_RM)
            ->assertJsonPath('data.1.supervisor_id', (string) $supervisor->id);
    }

    public function test_clients_are_the_state_corporations_and_government_entities_assigned_to_the_rm(): void
    {
        $rm = $this->makeRm();
        $other = $this->makeRm(['phone_number' => '254700000302']);

        $ministry = GovernmentEntity::create(['name' => 'Ministry of Testing', 'level' => GovernmentEntity::LEVEL_MINISTRY, 'type' => 'ministry', 'assigned_rm_id' => $rm->id]);
        GovernmentEntity::create(['name' => 'State Dept A', 'level' => GovernmentEntity::LEVEL_STATE_DEPARTMENT, 'type' => 'state_department', 'parent_id' => $ministry->id, 'assigned_rm_id' => $rm->id]);
        $deptB = GovernmentEntity::create(['name' => 'State Dept B', 'level' => GovernmentEntity::LEVEL_STATE_DEPARTMENT, 'type' => 'state_department', 'parent_id' => $ministry->id, 'assigned_rm_id' => $other->id]);
        // No RM of its own: covered by its state department's RM, as WIC's own pages count it
        StateCorporation::create(['name' => 'Under Dept B', 'classification' => 'State Corporation', 'phase' => StateCorporation::PHASE_TWO, 'ministry_id' => $deptB->id]);
        foreach (['Kenya Power', 'KenGen', 'KPLC'] as $name) {
            StateCorporation::create(['name' => $name, 'classification' => 'State Corporation', 'phase' => StateCorporation::PHASE_TWO, 'assigned_rm_id' => $rm->id]);
        }
        $client = StateCorporation::first();
        ClientReport::create(['state_corporation_id' => $client->id, 'rm_id' => $rm->id, 'report_date' => today(), 'engagement_type' => 'visit', 'outcome' => 'Met the CEO', 'current_stage' => 'engaged']);

        $all = $this->getJson('/api/agent360/v1/agents/metrics', $this->headers)->assertOk()->json('data');
        $figures = $all[$rm->id];
        $this->assertSame(1, collect($all[$other->id]['breakdown'])->firstWhere('key', 'state_corporations')['value']);

        // Every client counts (2026-11-30): the 3 state corporations plus the ministry and state department assigned
        $this->assertSame(5, $figures['clients']);
        $this->assertSame(['state_corporations' => 3, 'ministries' => 1, 'state_departments' => 1, 'institutions' => 0], collect($figures['breakdown'])->pluck('value', 'key')->all());
        $this->assertSame(1, collect($figures['activity'])->firstWhere('key', 'reports')['value']);
        $this->assertSame('0.00', collect($figures['activity'])->firstWhere('key', 'rm_commission')['value']);
    }

    public function test_it_creates_an_rm_login_and_returns_the_existing_one_instead_of_a_duplicate(): void
    {
        $response = $this->postJson('/api/agent360/v1/agents', ['name' => 'Felix Letia', 'phone' => '0722 000 111', 'email' => 'Felix@Example.com'], $this->headers)
            ->assertCreated()->assertJsonPath('created', true)->assertJsonPath('data.phone', '254722000111');

        $user = User::where('email', 'felix@example.com')->sole();
        $this->assertSame(User::ROLE_RM, $user->role);
        $this->assertTrue(Hash::check($response->json('temporary_password'), $user->password));
        $this->assertTrue(AuditLog::where('action', 'agent360.rm_created')->exists());

        $this->postJson('/api/agent360/v1/agents', ['name' => 'Felix', 'phone' => '0722000111', 'email' => 'other@example.com'], $this->headers)
            ->assertOk()->assertJsonPath('created', false)->assertJsonPath('data.id', (string) $user->id)->assertJsonPath('temporary_password', null);
    }

    public function test_it_blocks_and_unblocks_an_rm_and_cannot_touch_admins(): void
    {
        $rm = $this->makeRm();

        $this->postJson("/api/agent360/v1/agents/{$rm->id}/deactivate", [], $this->headers)->assertOk()->assertJsonPath('data.active', false);
        $this->assertFalse($rm->fresh()->is_active);

        $this->postJson("/api/agent360/v1/agents/{$rm->id}/activate", [], $this->headers)->assertOk()->assertJsonPath('data.active', true);
        $this->assertTrue($rm->fresh()->is_active);

        $admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'phone_number' => '254700000401']);
        $this->postJson("/api/agent360/v1/agents/{$admin->id}/deactivate", [], $this->headers)->assertNotFound();
        $this->assertTrue((bool) $admin->fresh()->is_active);
    }

    public function test_it_lists_the_records_behind_the_figures_with_the_best_known_county(): void
    {
        $rm = $this->makeRm();
        $nakuru = StateCorporation::create(['name' => 'County Government of Nakuru', 'classification' => 'County Government', 'phase' => StateCorporation::PHASE_TWO, 'assigned_rm_id' => $rm->id]);
        $kenGen = StateCorporation::create(['name' => 'KenGen', 'classification' => 'State Corporation', 'phase' => StateCorporation::PHASE_TWO, 'assigned_rm_id' => $rm->id]);
        ClientReport::create(['state_corporation_id' => $nakuru->id, 'rm_id' => $rm->id, 'report_date' => today(), 'engagement_type' => 'visit', 'outcome' => 'Met the CEO', 'current_stage' => 'engaged', 'contact_person' => 'Jane Doe']);
        ClientReport::create(['state_corporation_id' => $kenGen->id, 'rm_id' => $rm->id, 'report_date' => today(), 'engagement_type' => 'call', 'outcome' => 'Follow up', 'current_stage' => 'engaged']);

        $reports = $this->getJson('/api/agent360/v1/agents/records?type=reports', $this->headers)->assertOk()->json('data');

        $this->assertCount(2, $reports);
        $this->assertSame(['County Government of Nakuru', 'Nakuru', (string) $rm->id], [$reports[0]['title'], $reports[0]['county'], $reports[0]['agent_id']]);
        $this->assertSame('Jane Doe', collect($reports[0]['fields'])->firstWhere('key', 'contact')['value']);
        $this->assertNull($reports[1]['county']);

        // Every client, with whether its RM is active, inactive or missing
        $blocked = $this->makeRm(['phone_number' => '254700000309', 'is_active' => false]);
        StateCorporation::create(['name' => 'Held By Blocked', 'classification' => 'State Corporation', 'phase' => StateCorporation::PHASE_TWO, 'assigned_rm_id' => $blocked->id]);
        StateCorporation::create(['name' => 'Nobody', 'classification' => 'State Corporation', 'phase' => StateCorporation::PHASE_TWO]);

        $clients = $this->getJson('/api/agent360/v1/agents/records?type=clients', $this->headers)->assertOk()->json('data');
        $this->assertSame(['County Government of Nakuru', 'KenGen', 'Held By Blocked', 'Nobody'], array_column($clients, 'title'));
        $this->assertSame(['Active RM', 'Active RM', 'Inactive RM', 'No RM'], array_map(fn ($c) => collect($c['fields'])->firstWhere('key', 'rm_status')['value'], $clients));

        foreach (['lsos', 'payments', 'collections'] as $type) {
            $this->getJson('/api/agent360/v1/agents/records?type='.$type, $this->headers)->assertOk()->assertJsonCount(0, 'data');
        }
        $this->getJson('/api/agent360/v1/agents/records?type=other', $this->headers)->assertStatus(422);
    }

    public function test_it_lists_each_supervisor_with_their_area_and_team_by_the_allocation_rules(): void
    {
        $supervisor = User::factory()->create(['role' => User::ROLE_SUPERVISOR, 'name' => 'Milicent Morgan', 'phone_number' => '254700000390', 'email' => 'milicent@wic.test', 'is_active' => true]);
        $rm = $this->makeRm();
        $rm->update(['supervisor_id' => $supervisor->id]);
        foreach (range(1, 9) as $i) {
            StateCorporation::create(['name' => "Parastatal {$i}", 'classification' => 'State Corporation', 'phase' => StateCorporation::PHASE_TWO, 'assigned_rm_id' => $rm->id]);
        }
        foreach (['Nakuru', 'Baringo', 'Laikipia', 'Samburu'] as $name) {
            $county = StateCorporation::create(['name' => "County Government of {$name}", 'classification' => 'County Government', 'phase' => StateCorporation::PHASE_TWO]);
            SupervisorCounty::create(['supervisor_id' => $supervisor->id, 'state_corporation_id' => $county->id]);
        }

        $records = $this->getJson('/api/agent360/v1/agents/records?type=supervisors', $this->headers)->assertOk()->json('data');

        $this->assertCount(1, $records);
        $fields = collect($records[0]['fields'])->pluck('value', 'key');
        $this->assertSame(['Milicent Morgan', 'Area within the rules', null], [$records[0]['title'], $records[0]['status'], $records[0]['agent_id']]);
        $this->assertSame([4, 'Baringo, Laikipia, Nakuru, Samburu', 1, 9, 1, '254700000390'], [$fields['counties'], $fields['area'], $fields['rms'], $fields['accounts'], $fields['rms_over'], $fields['phone']]);
    }

    public function test_agent_360_sets_an_rms_supervisor_and_makes_an_rm_a_supervisor(): void
    {
        $rm = $this->makeRm();
        $peris = User::factory()->create(['role' => User::ROLE_RM, 'name' => 'Peris Nduta', 'phone_number' => '254700000391', 'is_active' => true]);

        // Not a supervisor yet
        $this->postJson("/api/agent360/v1/agents/{$rm->id}/supervisor", ['supervisor_id' => $peris->id], $this->headers)->assertStatus(422);

        $this->postJson("/api/agent360/v1/agents/{$peris->id}/make-supervisor", [], $this->headers)->assertOk()->assertJsonPath('data.role', User::ROLE_SUPERVISOR);
        $this->postJson("/api/agent360/v1/agents/{$rm->id}/supervisor", ['supervisor_id' => $peris->id], $this->headers)->assertOk()->assertJsonPath('data.supervisor_id', (string) $peris->id);
        $this->assertSame($peris->id, $rm->fresh()->supervisor_id);
        $this->assertTrue(AuditLog::where('action', 'agent360.rm_made_supervisor')->exists());

        $this->postJson("/api/agent360/v1/agents/{$rm->id}/supervisor", ['supervisor_id' => null], $this->headers)->assertOk();
        $this->assertNull($rm->fresh()->supervisor_id);
        // Only an RM goes in a team
        $this->postJson("/api/agent360/v1/agents/{$peris->id}/supervisor", ['supervisor_id' => null], $this->headers)->assertStatus(422);
    }

    public function test_agent_360_gives_a_client_to_another_rm(): void
    {
        $grace = $this->makeRm(['name' => 'Grace Wambui']);
        $felix = User::factory()->create(['role' => User::ROLE_RM, 'name' => 'Felix Letia', 'phone_number' => '254700000392', 'is_active' => true]);
        $blocked = User::factory()->create(['role' => User::ROLE_RM, 'name' => 'Blocked', 'phone_number' => '254700000393', 'is_active' => false]);
        $department = GovernmentEntity::create(['name' => 'State Department for Housing', 'level' => GovernmentEntity::LEVEL_STATE_DEPARTMENT, 'type' => 'state_department', 'assigned_rm_id' => $grace->id]);
        $client = StateCorporation::create(['name' => 'Kenya Power', 'classification' => 'State Corporation', 'phase' => StateCorporation::PHASE_TWO, 'ministry_id' => $department->id]);

        // The client follows its state department (Grace) until it gets an RM of its own
        $this->postJson("/api/agent360/v1/clients/sc-{$client->id}/agent", ['agent_id' => $felix->id], $this->headers)->assertOk()
            ->assertJson(['data' => ['id' => "sc-{$client->id}", 'agent_id' => (string) $felix->id, 'previous_agent_id' => (string) $grace->id]]);
        $this->assertSame($felix->id, $client->fresh()->assigned_rm_id);
        $this->assertTrue(AuditLog::where('action', 'agent360.client_reassigned')->exists());

        // A state department moves with the clients under it
        $this->postJson("/api/agent360/v1/clients/ge-{$department->id}/agent", ['agent_id' => $felix->id], $this->headers)->assertOk()
            ->assertJsonPath('data.previous_agent_id', (string) $grace->id);
        $this->assertSame($felix->id, $department->fresh()->assigned_rm_id);

        $records = collect($this->getJson('/api/agent360/v1/agents/records?type=clients', $this->headers)->assertOk()->json('data'));
        $this->assertSame((string) $felix->id, $records->firstWhere('id', "sc-{$client->id}")['agent_id']);

        $this->postJson("/api/agent360/v1/clients/sc-{$client->id}/agent", ['agent_id' => $blocked->id], $this->headers)->assertStatus(422);
        $this->postJson("/api/agent360/v1/clients/sc-{$client->id}/agent", ['agent_id' => 999999], $this->headers)->assertStatus(422);
        $this->postJson('/api/agent360/v1/clients/sc-999999/agent', ['agent_id' => $felix->id], $this->headers)->assertNotFound();
        $this->postJson("/api/agent360/v1/clients/x-{$client->id}/agent", ['agent_id' => $felix->id], $this->headers)->assertNotFound();
        $this->assertSame($felix->id, $client->fresh()->assigned_rm_id);
    }

    public function test_it_finds_one_user_by_exact_email_for_agent_360_staff_links(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'phone_number' => '254700000302', 'email' => 'Nancy@WIC.test', 'is_active' => true]);

        $this->getJson('/api/agent360/v1/users/lookup?email=nancy@wic.test', $this->headers)->assertOk()
            ->assertJson(['data' => ['id' => $admin->id, 'email' => 'Nancy@WIC.test', 'role' => 'admin', 'active' => true]]);
        $this->getJson('/api/agent360/v1/users/lookup?email=nobody@wic.test', $this->headers)->assertOk()->assertJson(['data' => null]);
        $this->getJson('/api/agent360/v1/users/lookup?email=nancy', $this->headers)->assertStatus(422);
        $this->getJson('/api/agent360/v1/users/lookup?email=nancy@wic.test', ['Authorization' => 'Bearer wrong'])->assertUnauthorized();
    }

    public function test_job_orders_are_sent_with_their_rm_client_and_category(): void
    {
        $rm = $this->makeRm();
        $client = StateCorporation::create(['name' => 'Kenyatta University', 'classification' => 'University', 'phase' => StateCorporation::PHASE_TWO, 'assigned_rm_id' => $rm->id]);
        JobOrder::create(['number' => 'JO-2026-0001', 'state_corporation_id' => $client->id, 'lot' => 2, 'rm_id' => $rm->id, 'stage' => 'received', 'status' => 'in_progress', 'value_minor' => 50_000_000, 'stage_changed_at' => now()]);

        $row = $this->getJson('/api/agent360/v1/agents/records?type=job_orders', $this->headers)->assertOk()->json('data.0');
        $this->assertSame(['jo-1', (string) $rm->id, 'Kenyatta University', '500000.00'], [$row['id'], $row['agent_id'], $row['title'], $row['amount']]);
        $fields = collect($row['fields'])->pluck('value', 'key');
        $this->assertSame(['JO-2026-0001', 'sc-'.$client->id, 'University'], [$fields['number'], $fields['client_id'], $fields['category']]);
    }

    public function test_opportunities_are_sent_under_the_clients_rm_with_their_stage(): void
    {
        $rm = $this->makeRm();
        $open = StateCorporation::create(['name' => 'Kenyatta University', 'classification' => 'University', 'phase' => StateCorporation::PHASE_TWO, 'assigned_rm_id' => $rm->id]);
        $won = StateCorporation::create(['name' => 'KenGen', 'classification' => 'State Corporation', 'phase' => StateCorporation::PHASE_TWO, 'assigned_rm_id' => $rm->id]);
        $open->opportunities()->update(['stage' => SalesPipeline::NEGOTIATION]);
        $won->opportunities()->update(['stage' => SalesPipeline::CLOSING, 'outcome' => SalesPipeline::WON]);

        $rows = collect($this->getJson('/api/agent360/v1/agents/records?type=opportunities', $this->headers)->assertOk()->json('data'))->keyBy('title');
        $this->assertSame([(string) $rm->id, 'Negotiation'], [$rows['Kenyatta University']['agent_id'], $rows['Kenyatta University']['status']]);
        $this->assertSame('Became a job order', $rows['KenGen']['status']);
        $this->assertSame('sc-'.$open->id, collect($rows['Kenyatta University']['fields'])->firstWhere('key', 'client_id')['value']);
    }
}
