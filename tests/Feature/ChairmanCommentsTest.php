<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\ChairmanComment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Chairman's comments (2026-12-03, the boss): an admin or the Head of Execution comments on an RM's account; only
 * that RM sees it, on their dashboard, and the writer sees when it was read.
 */
class ChairmanCommentsTest extends TestCase
{
    use RefreshDatabase;

    private int $phone = 254700002000;

    private function make(string $role, string $name): User
    {
        return User::factory()->create(['role' => $role, 'name' => $name, 'phone_number' => (string) $this->phone++, 'is_active' => true]);
    }

    public function test_the_admin_and_head_of_operations_comment_and_only_that_rm_sees_it(): void
    {
        $admin = $this->make(User::ROLE_ADMIN, 'Admin');
        $headOfOps = $this->make(User::ROLE_HEAD_OF_OPERATIONS, 'Oscar Head of Ops');
        $grace = $this->make(User::ROLE_RM, 'Grace Wambui');
        $felix = $this->make(User::ROLE_RM, 'Felix Letia');

        $this->actingAs($admin)->get(route('admin.chairman-comments.index', ['rm' => $grace->id]))->assertOk()->assertSee('Comments to Grace Wambui');
        $this->actingAs($admin)->post(route('admin.chairman-comments.store'), ['rm_id' => $grace->id, 'body' => 'Well done on KenGen, keep it up.'])->assertSessionHasNoErrors();
        $this->actingAs($headOfOps)->post(route('admin.chairman-comments.store'), ['rm_id' => $grace->id, 'body' => 'Log your reports daily.'])->assertSessionHasNoErrors();
        $this->actingAs($admin)->post(route('admin.chairman-comments.store'), ['rm_id' => $admin->id, 'body' => 'Not an RM'])->assertSessionHasErrors('rm_id');
        $this->actingAs($admin)->post(route('admin.chairman-comments.store'), ['rm_id' => $grace->id, 'body' => ''])->assertSessionHasErrors('body');
        $this->assertSame(2, ChairmanComment::count());
        $this->assertSame(2, AuditLog::where('action', 'chairman_comment.created')->count());

        // Only Grace sees them, marked new the first time
        $this->actingAs($felix)->get(route('rm.dashboard'))->assertOk()->assertDontSee("Chairman's comments", false)->assertDontSee('Well done on KenGen');
        $this->actingAs($grace)->get(route('rm.dashboard'))->assertOk()->assertSee("Chairman's comments", false)->assertSee('Well done on KenGen, keep it up.')->assertSee('Log your reports daily.')->assertSee('New');
        $this->assertSame(0, ChairmanComment::whereNull('read_at')->count());
        $this->actingAs($grace)->get(route('rm.dashboard'))->assertOk()->assertDontSee('>New<', false);
        $this->actingAs($admin)->get(route('admin.chairman-comments.index'))->assertOk()->assertSee('Read ');

        $this->actingAs($headOfOps)->delete(route('admin.chairman-comments.destroy', ChairmanComment::first()))->assertRedirect();
        $this->assertSame(1, ChairmanComment::count());
    }

    public function test_nobody_else_writes_them(): void
    {
        $grace = $this->make(User::ROLE_RM, 'Grace Wambui');
        foreach ([User::ROLE_SALES_ADMIN, User::ROLE_EXECUTION_MANAGER, User::ROLE_OFFICE_ADMIN, User::ROLE_RM] as $role) {
            $user = $this->make($role, 'Someone '.$role);
            $this->actingAs($user)->get(route('admin.chairman-comments.index'))->assertForbidden();
            $this->actingAs($user)->post(route('admin.chairman-comments.store'), ['rm_id' => $grace->id, 'body' => 'Hello'])->assertForbidden();
        }
        $this->assertSame(0, ChairmanComment::count());
    }

    public function test_the_head_of_sales_writes_them_too(): void
    {
        $grace = $this->make(User::ROLE_RM, 'Grace Wambui');
        $kenneth = $this->make(User::ROLE_HEAD_OF_SALES, 'Kenneth Wambu');

        $this->assertContains("Chairman's Comments", array_column($kenneth->navLinks(), 'label'));
        $this->actingAs($kenneth)->get(route('admin.chairman-comments.index'))->assertOk();
        $this->actingAs($kenneth)->post(route('admin.chairman-comments.store'), ['rm_id' => $grace->id, 'body' => 'Follow up Kenya Power this week'])->assertRedirect();
        $this->assertSame([$kenneth->id, $grace->id], [ChairmanComment::sole()->author_id, ChairmanComment::sole()->rm_id]);
    }
}
