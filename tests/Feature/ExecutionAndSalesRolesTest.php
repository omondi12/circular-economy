<?php

namespace Tests\Feature;

use App\Models\Lso;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Roles (2026-11-30, the boss): Execution Manager replaces Operations; Head of Sales and Head of Operations are new,
 * named as in Agent 360. An RM's LSOs outlive their account.
 */
class ExecutionAndSalesRolesTest extends TestCase
{
    use RefreshDatabase;

    public function test_operations_accounts_become_execution_managers_with_the_same_access(): void
    {
        $josephine = User::factory()->create(['role' => User::ROLE_EXECUTION_MANAGER, 'phone_number' => '254700000951']);
        DB::table('users')->where('id', $josephine->id)->update(['role' => 'operations']);

        $migration = require database_path('migrations/2026_11_30_160340_rename_operations_role_to_execution_manager.php');
        $migration->up();

        $josephine->refresh();
        $this->assertSame('execution_manager', $josephine->role);
        $this->assertSame('Execution Manager', $josephine->roleLabel());
        $this->assertTrue($josephine->canAccessAdminArea() && $josephine->canAllocateRms());
        $this->actingAs($josephine)->get(route('admin.dashboard'))->assertOk();
    }

    public function test_an_admin_can_give_the_new_roles_the_head_of_operations_reaches_the_admin_area_and_the_head_of_sales_only_sales(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'phone_number' => '254700000952']);
        $staff = User::factory()->create(['role' => User::ROLE_RM, 'phone_number' => '254700000953']);

        $this->actingAs($admin)->get(route('admin.users.edit', $staff))->assertOk()
            ->assertSee('Execution Manager')->assertSee('Head of Sales')->assertSee('Head of Operations')->assertDontSee('value="operations"', false);

        foreach ([User::ROLE_HEAD_OF_SALES, User::ROLE_HEAD_OF_OPERATIONS] as $role) {
            $this->actingAs($admin)->put(route('admin.users.update', $staff), ['name' => $staff->name, 'email' => $staff->email, 'phone_number' => $staff->phone_number, 'role' => $role])->assertRedirect();
            $staff->refresh();
            $this->assertSame($role, $staff->role);
            $this->assertFalse($staff->canManageLsoFinance());
        }
        $this->actingAs($staff)->get(route('admin.dashboard'))->assertOk();

        // The Head of Sales: sales only, no admin functions (the boss, 2026-11-30); every supervisor reports to them
        $staff->update(['role' => User::ROLE_HEAD_OF_SALES, 'name' => 'Hannah Wairimu']);
        $this->assertSame('sales.dashboard', $staff->homeRouteName());
        foreach (['admin.dashboard', 'admin.users', 'admin.assign-rms', 'admin.audit-log', 'admin.lsos.index', 'admin.rm-targets.index'] as $route) {
            $this->actingAs($staff)->get(route($route))->assertForbidden();
        }
        foreach (['pipeline.index', 'pipeline.review', 'approvals.index', 'sales.dashboard', 'reports.index'] as $route) {
            $this->actingAs($staff)->get(route($route))->assertOk();
        }
        $this->assertFalse($staff->canAccessAdminArea() || $staff->canAllocateRms());
        User::factory()->create(['role' => User::ROLE_SUPERVISOR, 'name' => 'Allan Sifuna', 'phone_number' => '254700000956']);
        $this->actingAs($admin)->get(route('admin.users'))->assertSee('Reports to')->assertSee('Hannah Wairimu');
    }

    public function test_an_rm_with_lsos_is_deactivated_not_deleted(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'phone_number' => '254700000954']);
        $rm = User::factory()->create(['role' => User::ROLE_RM, 'phone_number' => '254700000955']);
        Lso::create([
            'reference_number' => 'LSO-9', 'user_id' => $rm->id, 'customer_name' => 'Kenya Power', 'original_amount_minor' => 100,
            'issue_date' => '2026-11-01', 'document_path' => 'x.pdf', 'document_original_filename' => 'x.pdf',
        ]);

        $this->actingAs($admin)->delete(route('admin.users.destroy', $rm))->assertRedirect()->assertSessionHas('error');
        $this->assertModelExists($rm);
        $this->assertSame(1, Lso::count());
    }
}
