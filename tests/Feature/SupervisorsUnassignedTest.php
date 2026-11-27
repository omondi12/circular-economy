<?php

namespace Tests\Feature;

use App\Models\GovernmentEntity;
use App\Models\StateCorporation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The supervisors page ends with "Unassigned" (2026-11-27, the boss's supervisor number 11): RMs with no supervisor and
 * the accounts with no RM, which Agent 360 also receives.
 */
class SupervisorsUnassignedTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_supervisors_page_ends_with_unassigned_rms_and_accounts(): void
    {
        config(['services.public_dashboard.key' => 'boss-key', 'services.agent360.key' => 'test-key-123']);

        $allan = User::factory()->create(['role' => User::ROLE_SUPERVISOR, 'name' => 'Allan Sifuna', 'phone_number' => '254700000501']);
        $grace = User::factory()->create(['role' => User::ROLE_RM, 'name' => 'Grace Wambui', 'phone_number' => '254700000502', 'supervisor_id' => $allan->id]);
        $nora = User::factory()->create(['role' => User::ROLE_RM, 'name' => 'Nora Free', 'phone_number' => '254700000503']);
        User::factory()->create(['role' => User::ROLE_RM, 'name' => 'Blocked Free', 'phone_number' => '254700000504', 'is_active' => false]);

        StateCorporation::create(['name' => 'Kenya Power', 'classification' => 'State Corporation', 'phase' => StateCorporation::PHASE_TWO, 'assigned_rm_id' => $grace->id]);
        StateCorporation::create(['name' => 'Held By Nora', 'classification' => 'State Corporation', 'phase' => StateCorporation::PHASE_TWO, 'assigned_rm_id' => $nora->id]);
        StateCorporation::create(['name' => 'Nobody Corp', 'classification' => 'State Corporation', 'phase' => StateCorporation::PHASE_TWO]);
        GovernmentEntity::create(['name' => 'Ministry With RM', 'level' => GovernmentEntity::LEVEL_MINISTRY, 'type' => 'ministry', 'assigned_rm_id' => $grace->id]);
        GovernmentEntity::create(['name' => 'Ministry Of Nobody', 'level' => GovernmentEntity::LEVEL_MINISTRY, 'type' => 'ministry']);
        GovernmentEntity::create(['name' => 'State Department Of Nobody', 'level' => GovernmentEntity::LEVEL_STATE_DEPARTMENT, 'type' => 'state_department']);

        $this->get(route('supervisors.index', ['key' => 'boss-key']))->assertOk()
            ->assertSeeInOrder(['Allan Sifuna', 'Unassigned', 'RMs with no supervisor, and accounts with no RM', 'Total'])
            ->assertSee('1 held by RMs with no supervisor')->assertSee('1 clients with no RM')->assertSee('2 government bodies with no RM');

        $view = $this->get(route('supervisors.index', ['key' => 'boss-key']))->viewData('unassigned');
        $this->assertSame(['rmCount' => 1, 'clientsOfRmsWithout' => 1, 'corporationsWithoutRm' => 1, 'bodiesWithoutRm' => 2, 'clientCount' => 4], $view);

        // Agent 360 gets the government bodies with no RM too
        $clients = collect($this->getJson('/api/agent360/v1/agents/records?type=clients', ['Authorization' => 'Bearer test-key-123'])->assertOk()->json('data'));
        $bodies = $clients->filter(fn (array $c) => str_starts_with($c['id'], 'ge-'));
        $this->assertSame(['Ministry With RM', 'Ministry Of Nobody', 'State Department Of Nobody'], $bodies->pluck('title')->values()->all());
        $this->assertSame([(string) $grace->id, null, null], $bodies->pluck('agent_id')->values()->all());
        $this->assertSame(['Active RM', 'No RM', 'No RM'], $bodies->map(fn ($c) => collect($c['fields'])->firstWhere('key', 'rm_status')['value'])->values()->all());
    }
}
