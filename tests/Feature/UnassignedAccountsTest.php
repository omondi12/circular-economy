<?php

namespace Tests\Feature;

use App\Models\GovernmentEntity;
use App\Models\StateCorporation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Accounts with no RM (2026-11-27) still reach Agent 360. The supervisors page went with the supervisor role
 * (2026-12-14); its old address now lands on the relationship managers page.
 */
class UnassignedAccountsTest extends TestCase
{
    use RefreshDatabase;

    public function test_agent_360_receives_government_bodies_with_and_without_an_rm(): void
    {
        config(['services.agent360.key' => 'test-key-123']);

        $grace = User::factory()->create(['role' => User::ROLE_RM, 'name' => 'Grace Wambui', 'phone_number' => '254700000502']);
        GovernmentEntity::create(['name' => 'Ministry With RM', 'level' => GovernmentEntity::LEVEL_MINISTRY, 'type' => 'ministry', 'assigned_rm_id' => $grace->id]);
        GovernmentEntity::create(['name' => 'Ministry Of Nobody', 'level' => GovernmentEntity::LEVEL_MINISTRY, 'type' => 'ministry']);
        GovernmentEntity::create(['name' => 'State Department Of Nobody', 'level' => GovernmentEntity::LEVEL_STATE_DEPARTMENT, 'type' => 'state_department']);
        StateCorporation::create(['name' => 'Nobody Corp', 'classification' => 'State Corporation', 'phase' => StateCorporation::PHASE_TWO]);

        $clients = collect($this->getJson('/api/agent360/v1/agents/records?type=clients', ['Authorization' => 'Bearer test-key-123'])->assertOk()->json('data'));
        $bodies = $clients->filter(fn (array $c) => str_starts_with($c['id'], 'ge-'));
        $this->assertSame(['Ministry With RM', 'Ministry Of Nobody', 'State Department Of Nobody'], $bodies->pluck('title')->values()->all());
        $this->assertSame([(string) $grace->id, null, null], $bodies->pluck('agent_id')->values()->all());
        $this->assertSame(['Active RM', 'No RM', 'No RM'], $bodies->map(fn ($c) => collect($c['fields'])->firstWhere('key', 'rm_status')['value'])->values()->all());
    }

    public function test_the_old_supervisors_page_redirects_to_the_relationship_managers(): void
    {
        config(['services.public_dashboard.key' => 'boss-key']);

        $this->get('/supervisors?key=boss-key')->assertStatus(301)->assertRedirect('/relationship-managers');
    }
}
