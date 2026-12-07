<?php

namespace Tests\Feature;

use App\Models\JobOrder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Job order numbers have 5 digits (2026-12-07, the boss): JO-2026-00001, and repeat runs never set the sequence.
 */
class JobOrderNumberTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function jobOrder(string $number): void
    {
        JobOrder::create(['number' => $number, 'lot' => 1, 'stage' => 'received', 'status' => 'in_progress', 'stage_changed_at' => now()]);
    }

    public function test_numbers_have_five_digits_and_follow_the_highest_of_the_year(): void
    {
        Carbon::setTestNow('2026-12-07 10:00');
        $this->assertSame('JO-2026-00001', JobOrder::nextNumber());

        $this->jobOrder('JO-2026-00001');
        $this->jobOrder('JO-2026-00002');
        $this->jobOrder('JO-2026-00001-R2');
        $this->assertSame('JO-2026-00003', JobOrder::nextNumber());
    }

    public function test_a_new_year_starts_again_at_one(): void
    {
        Carbon::setTestNow('2026-12-31 10:00');
        $this->jobOrder('JO-2026-00007');

        Carbon::setTestNow('2027-01-02 10:00');
        $this->assertSame('JO-2027-00001', JobOrder::nextNumber());
    }

    public function test_the_migration_pads_existing_numbers(): void
    {
        $this->jobOrder('JO-2026-0001');
        $this->jobOrder('JO-2026-0001-R2');
        $this->jobOrder('JO-2026-00002');

        $migration = require database_path('migrations/2026_12_07_111224_pad_job_order_numbers_to_five_digits.php');
        $migration->up();

        $this->assertSame(['JO-2026-00001', 'JO-2026-00001-R2', 'JO-2026-00002'], JobOrder::orderBy('id')->pluck('number')->all());
    }
}
