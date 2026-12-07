<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Job order numbers go from 4 to 5 digits (2026-12-07, the boss): JO-2026-0001 becomes JO-2026-00001, and a repeat run
 * JO-2026-0001-R2 becomes JO-2026-00001-R2. New numbers already come out with 5 digits (JobOrder::nextNumber).
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->renumber('/^(JO-\d{4}-)(\d{4})((?:-R\d+)?)$/', fn (array $m) => $m[1].'0'.$m[2].$m[3]);
    }

    public function down(): void
    {
        $this->renumber('/^(JO-\d{4}-)0(\d{4})((?:-R\d+)?)$/', fn (array $m) => $m[1].$m[2].$m[3]);
    }

    /**
     * @param  callable(array<int, string>): string  $rename
     */
    private function renumber(string $pattern, callable $rename): void
    {
        DB::table('job_orders')->where('number', 'like', 'JO-%')->orderBy('id')->get(['id', 'number'])
            ->each(function (object $jobOrder) use ($pattern, $rename) {
                if (preg_match($pattern, $jobOrder->number, $m)) {
                    DB::table('job_orders')->where('id', $jobOrder->id)->update(['number' => $rename($m)]);
                }
            });
    }
};
