<?php

namespace Tests\Feature;

use App\Models\StateCorporation;
use App\Models\User;
use App\Services\RmAllocation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The boss's allocation rule (2026-11-03): no RM above 7 accounts. Supervisor areas and team balancing went with the
 * supervisor role (2026-12-14); the operator still sees the rules check.
 */
class RmAllocationTest extends TestCase
{
    use RefreshDatabase;

    private int $phone = 254700000400;

    private function user(string $name, string $role): User
    {
        return User::factory()->create(['name' => $name, 'role' => $role, 'phone_number' => (string) $this->phone++, 'is_active' => true]);
    }

    private function client(string $name, ?User $rm = null): StateCorporation
    {
        return StateCorporation::create(['name' => $name, 'classification' => 'State Corporation', 'phase' => StateCorporation::PHASE_TWO, 'assigned_rm_id' => $rm?->id]);
    }

    public function test_the_rules_check_shows_rms_over_seven_accounts_and_clients_to_sort_out(): void
    {
        $operator = $this->user('Josephine Kimani', User::ROLE_EXECUTION_MANAGER);
        $grace = $this->user('Grace Wambui', User::ROLE_RM);
        $felix = $this->user('Felix Letia', User::ROLE_RM);
        foreach (range(1, 9) as $i) {
            $this->client("Parastatal {$i}", $grace);
        }
        $this->client('Nobody Corp');

        $check = app(RmAllocation::class)->check();
        $this->assertSame([$grace->id], $check['over']->pluck('rm.id')->all());
        $this->assertSame([$felix->id], $check['empty']->pluck('rm.id')->all());
        $this->assertSame(['Nobody Corp'], $check['unassigned']->all());

        $this->actingAs($operator)->get(route('admin.allocation.index'))->assertOk()
            ->assertSee('Rules check')->assertSee('Grace Wambui')->assertSee('Nobody Corp');
    }

    public function test_an_rm_cannot_open_the_rules(): void
    {
        $this->actingAs($this->user('New RM', User::ROLE_RM))->get(route('admin.allocation.index'))->assertForbidden();
    }
}
