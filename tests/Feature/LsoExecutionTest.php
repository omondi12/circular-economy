<?php

namespace Tests\Feature;

use App\Models\JobOrder;
use App\Models\Lso;
use App\Models\LsoPayment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * The execution dashboard (was LSO execution): job orders by stage and Execution Manager, and a read-only Finance
 * panel with how much of each order has been collected in confirmed payments, on the boss's dashboard link.
 */
class LsoExecutionTest extends TestCase
{
    use RefreshDatabase;

    private User $allan;

    private User $kadir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-11-26 10:00'));
        config(['services.public_dashboard.key' => 'boss-key']);

        $admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'phone_number' => '254700000400']);
        $this->allan = User::factory()->create(['role' => User::ROLE_SUPERVISOR, 'name' => 'Allan Sifuna', 'phone_number' => '254700000401']);
        $this->kadir = User::factory()->create(['role' => User::ROLE_SUPERVISOR, 'name' => 'Kadir Miriam', 'phone_number' => '254700000402']);
        $grace = User::factory()->create(['role' => User::ROLE_RM, 'name' => 'Grace Wambui', 'phone_number' => '254700000403', 'supervisor_id' => $this->allan->id]);
        $zamar = User::factory()->create(['role' => User::ROLE_RM, 'name' => 'Zamar Muthoni', 'phone_number' => '254700000404', 'supervisor_id' => $this->kadir->id]);

        $lso = fn (User $rm, string $ref, int $kes, string $on, string $status = Lso::STATUS_ACTIVE) => Lso::create([
            'reference_number' => $ref, 'user_id' => $rm->id, 'customer_name' => 'Kenya Power', 'original_amount_minor' => $kes * 100,
            'issue_date' => $on, 'status' => $status, 'document_path' => 'lso-documents/x.pdf', 'document_original_filename' => 'x.pdf', 'created_by' => $admin->id,
        ]);
        $pay = fn (Lso $l, int $kes, string $status = LsoPayment::STATUS_CONFIRMED) => LsoPayment::create([
            'lso_id' => $l->id, 'amount_minor' => $kes * 10, 'gross_amount_minor' => $kes * 100, 'collected_at' => '2026-11-15', 'status' => $status, 'recorded_by' => $admin->id,
        ]);

        $pay($lso($grace, 'LSO-1', 1_000_000, '2026-11-10'), 250_000);
        $pay($lso($grace, 'LSO-2', 500_000, '2026-10-05', Lso::STATUS_FULLY_PAID), 500_000);
        $old = $lso($zamar, 'LSO-3', 2_000_000, '2026-09-29');
        $pay($old, 900_000, LsoPayment::STATUS_RECORDED);
        $lso($zamar, 'LSO-4', 900_000, '2026-11-01', Lso::STATUS_CANCELLED);
    }

    public function test_the_boss_sees_how_much_of_each_order_is_collected_by_supervisor_and_rm(): void
    {
        $this->get('/lso-execution')->assertRedirect('/login');

        $response = $this->get('/lso-execution?key=boss-key')->assertOk()
            ->assertSee('Execution dashboard')->assertSee('Finance')->assertDontSee('By supervisor')->assertSee('LSO-1')->assertSee('LSO-3')->assertSee('Stalled')
            ->assertSee('Allan Sifuna')->assertSee('Kadir Miriam')->assertSee('KES 3.50M')->assertSee('KES 750,000');

        $total = $response->viewData('total');
        $this->assertSame(['count' => 3, 'value' => 350_000_000, 'received' => 75_000_000, 'balance' => 275_000_000, 'pct' => 21.4], array_intersect_key($total, array_flip(['count', 'value', 'received', 'balance', 'pct'])));
        $this->assertSame([1, 1, 1], [$total['cancelled'], $total['stale'], $total['executed']]);

        $orders = $response->viewData('orders');
        $this->assertSame('LSO-3', $orders->first()['reference']);
        $this->assertSame(25.0, $orders->firstWhere('reference', 'LSO-1')['pct']);
        $response->assertViewMissing('bySupervisor')->assertViewMissing('pipeline');
    }

    public function test_filters_narrow_by_issue_date_supervisor_and_lot_and_the_dashboard_links_it(): void
    {
        $this->get('/lso-execution?key=boss-key&from=2026-11-01')->assertOk()->assertSee('LSO-1')->assertDontSee('LSO-3');
        $manager = User::factory()->create(['role' => User::ROLE_EXECUTION_MANAGER, 'name' => 'Esther Execution', 'phone_number' => '254700000409']);
        JobOrder::create(['number' => 'JO-2026-0001', 'lot' => 1, 'stage' => 'received', 'status' => 'in_progress', 'execution_manager_id' => $manager->id, 'stage_changed_at' => now()]);
        JobOrder::create(['number' => 'JO-2026-0002', 'lot' => 2, 'stage' => 'received', 'status' => 'in_progress', 'stage_changed_at' => now()]);
        $this->get('/lso-execution?manager_id='.$manager->id)->assertOk()->assertSee('JO-2026-0001')->assertDontSee('JO-2026-0002')->assertSee('Esther Execution');
        $this->get('/lso-execution?kind=disposal')->assertOk()->assertSee('No orders match these filters.');
        $this->get('/')->assertSee(route('lso-execution.index'));
    }
}
