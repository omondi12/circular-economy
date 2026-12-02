<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\GovernmentEntity;
use App\Models\StateCorporation;
use App\Models\User;
use App\Services\RandomAllocation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Random allocation of the accounts nobody works, government bodies included, and assigning one institution
 * (2026-12-02).
 */
class RandomAllocationTest extends TestCase
{
    use RefreshDatabase;

    private int $phone = 254700000700;

    private function user(string $name, string $role, ?User $supervisor = null, bool $active = true): User
    {
        return User::factory()->create(['name' => $name, 'role' => $role, 'phone_number' => (string) $this->phone++, 'is_active' => $active, 'supervisor_id' => $supervisor?->id]);
    }

    private function company(string $name, ?User $rm = null): StateCorporation
    {
        return StateCorporation::create(['name' => $name, 'classification' => 'State Corporation', 'phase' => StateCorporation::PHASE_TWO, 'assigned_rm_id' => $rm?->id]);
    }

    public function test_unallocated_accounts_are_dealt_evenly_to_team_rms_after_a_preview(): void
    {
        $operator = $this->user('Josephine Kimani', User::ROLE_EXECUTION_MANAGER);
        $supervisor = $this->user('Allan Sifuna', User::ROLE_SUPERVISOR);
        $grace = $this->user('Grace Wambui', User::ROLE_RM, $supervisor);
        $felix = $this->user('Felix Letia', User::ROLE_RM, $supervisor);
        $loner = $this->user('Nora Free', User::ROLE_RM); // in no team: gets nothing
        $gone = $this->user('Former Rm', User::ROLE_RM, $supervisor, active: false);

        $this->company('Kenya Power', $grace);
        $this->company('KenGen', $grace);
        $free = $this->company('Nobody Corp');
        $held = $this->company('Old Client', $gone);
        $ministry = GovernmentEntity::create(['name' => 'Ministry of Nothing', 'type' => 'ministry', 'level' => GovernmentEntity::LEVEL_MINISTRY]);
        $department = GovernmentEntity::create(['name' => 'State Department for Nothing', 'type' => 'state_department', 'level' => GovernmentEntity::LEVEL_STATE_DEPARTMENT, 'parent_id' => $ministry->id, 'assigned_rm_id' => $loner->id]);
        $institution = GovernmentEntity::create(['name' => 'Nothing Institute', 'type' => 'institution', 'level' => GovernmentEntity::LEVEL_INSTITUTION, 'parent_id' => $department->id]);

        $service = app(RandomAllocation::class);
        // Ministry, institution, Nobody Corp and the deactivated RM's client; the department has a working RM
        $this->assertEqualsCanonicalizing(['ge-'.$ministry->id, 'ge-'.$institution->id, 'sc-'.$free->id, 'sc-'.$held->id], $service->unallocated()->pluck('key')->all());
        $this->assertSame(['Felix Letia', 'Grace Wambui'], $service->rms()->pluck('name')->all());

        $this->actingAs($operator);
        $this->get(route('admin.allocation.index'))->assertOk()->assertSee('4 accounts have no working RM')->assertSee('Allocate them at random');
        $this->get(route('admin.allocation.random', ['seed' => 42]))->assertOk()->assertSee('Nothing has moved yet')->assertSee('Nothing Institute')->assertSee('Former Rm (deactivated)');
        $this->assertNull($free->fresh()->assigned_rm_id);

        $this->post(route('admin.allocation.random.apply'), ['seed' => 42])->assertRedirect(route('admin.allocation.index'))->assertSessionHas('status', '4 unallocated accounts allocated to RMs at random.');

        // Grace had 2, Felix 0: Felix gets 3, Grace 1, so each ends with 3
        $assigned = collect([$ministry->fresh(), $institution->fresh(), $free->fresh(), $held->fresh()])->pluck('assigned_rm_id')->countBy();
        $this->assertSame(3, $assigned[$felix->id]);
        $this->assertSame(1, $assigned[$grace->id]);
        $this->assertSame(0, $service->unallocated()->count());
        $this->assertSame(4, AuditLog::whereIn('action', ['client.rm_assigned', 'government_body.rm_assigned'])->count());
        $this->assertSame(1, AuditLog::where('action', 'accounts.randomly_allocated')->count());
    }

    public function test_an_rm_cannot_allocate_and_an_institution_can_be_assigned_on_its_own(): void
    {
        $admin = $this->user('Admin', User::ROLE_ADMIN);
        $supervisor = $this->user('Allan Sifuna', User::ROLE_SUPERVISOR);
        $rm = $this->user('Grace Wambui', User::ROLE_RM, $supervisor);
        $institution = GovernmentEntity::create(['name' => 'Nothing Institute', 'type' => 'institution', 'level' => GovernmentEntity::LEVEL_INSTITUTION]);

        $this->actingAs($rm)->get(route('admin.allocation.random'))->assertForbidden();

        $this->actingAs($admin)->get(route('admin.assign-rms', ['view' => 'institutions', 'status' => 'unassigned']))->assertOk()->assertSee('Nothing Institute')->assertSee('1 with no RM');
        $this->post(route('admin.assign-rms.institutions.update', $institution), ['assigned_rm_id' => $rm->id])->assertSessionHas('status', 'Nothing Institute assigned to Grace Wambui.');
        $this->assertSame($rm->id, $institution->fresh()->assigned_rm_id);
        $this->assertSame(1, AuditLog::where('action', 'government_body.rm_assigned')->count());
    }
}
