<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\ClientReport;
use App\Models\Opportunity;
use App\Support\SalesPipeline;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Start WIC's orders from zero (2026-11-30, the boss): every LSO, payment, collection, Lot 2 revenue line, service
 * order, job order and approval request is removed, so clients come back through the stages and job orders. Reports
 * stay, and so do clients, opportunities, contacts and next actions. Opportunities that were won from the removed
 * orders reopen at the stage of their latest report (Closing if that report was at an execution stage).
 *
 * Everything removed is first written to a JSON backup on the private disk. --dry-run only counts; --force runs.
 */
class ResetOrders extends Command
{
    protected $signature = 'wic:reset-orders {--dry-run : Only show what would be removed} {--force : Remove it}';

    protected $description = 'Remove every LSO, collection, order, job order and approval (keeping reports), after a backup';

    /**
     * Child tables first, so foreign keys allow each delete.
     *
     * @var list<string>
     */
    private const TABLES = [
        'approval_steps', 'sales_requests', 'job_order_stage_histories', 'lso_lots', 'lso_payments', 'collections',
        'job_orders', 'service_orders', 'lsos',
    ];

    public function handle(): int
    {
        $counts = collect(self::TABLES)->mapWithKeys(fn (string $t) => [$t => DB::table($t)->count()]);
        $won = Opportunity::where('outcome', SalesPipeline::WON)->count();
        foreach ($counts as $table => $n) {
            $this->line(str_pad($table, 28).$n);
        }
        $this->line(str_pad('won opportunities to reopen', 28).$won);
        $this->line(str_pad('reports (kept)', 28).ClientReport::count());

        if ($this->option('dry-run') || ! $this->option('force')) {
            $this->warn($this->option('dry-run') ? 'Dry run: nothing removed.' : 'Nothing removed. Run again with --force to remove all of the above.');

            return self::SUCCESS;
        }

        $path = 'backups/wic-reset-orders-'.now()->format('Y-m-d-His').'.json';
        Storage::disk('local')->put($path, json_encode(
            collect(self::TABLES)->mapWithKeys(fn (string $t) => [$t => DB::table($t)->get()])->all() + ['opportunities' => Opportunity::where('outcome', SalesPipeline::WON)->get()],
            JSON_PRETTY_PRINT,
        ));
        $this->info('Backup written to storage/app/private/'.$path);

        DB::transaction(function () use ($counts) {
            foreach (self::TABLES as $table) {
                DB::table($table)->delete();
            }

            foreach (Opportunity::where('outcome', SalesPipeline::WON)->get() as $opportunity) {
                $latest = $opportunity->reports()->orderByDesc('report_date')->orderByDesc('id')->first();
                $map = $latest ? SalesPipeline::fromLegacy($latest->stage, (string) $latest->current_stage) : null;
                $stage = $latest?->isStructured() ? $latest->stage : ($map['stage'] ?? null);
                $stage = $stage && $map['outcome'] !== SalesPipeline::WON && array_key_exists($stage, SalesPipeline::STAGES) ? $stage : SalesPipeline::CLOSING;

                $opportunity->legacy_execution_stage = null;
                $opportunity->won_at = null;
                $opportunity->moveTo(['stage' => $stage, 'outcome' => null], 'system', 'Orders reset to zero: back in the pipeline');
            }

            AuditLog::record('wic.orders_reset', null, ['removed' => $counts->all()]);
        });

        $this->info('Done. Orders start from zero; reports are kept.');

        return self::SUCCESS;
    }
}
