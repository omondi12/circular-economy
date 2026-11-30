<?php

namespace App\Console\Commands;

use App\Services\PipelineBackfill;
use Illuminate\Console\Command;

/**
 * Gives every client a pipeline stage from the old reports and links orders (2026-11-30). Run once after the
 * deploy that adds the pipeline tables; safe to run again. --check only prints the verification.
 */
class BackfillPipeline extends Command
{
    protected $signature = 'pipeline:backfill {--check : Only show the verification counts}';

    protected $description = 'Create an opportunity for every client from its reports and orders, then verify';

    public function handle(PipelineBackfill $backfill): int
    {
        if (! $this->option('check')) {
            foreach ($backfill->run() as $step => $count) {
                $this->line(str_pad(str_replace('_', ' ', $step), 28).$count);
            }
            $this->newLine();
        }

        $check = $backfill->verify();
        $this->line('Clients: '.$check['clients'].' · without a stage: '.$check['clients_without_stage'].' · opportunities: '.$check['opportunities']);
        $this->line('Open by stage: '.json_encode($check['by_stage']));
        $this->line('Outcomes: '.json_encode($check['by_outcome']).' · by lot: '.json_encode($check['by_lot']));
        $this->line('Low confidence: '.$check['low_confidence'].' · review stage: '.$check['review_stage']);
        $this->line('LSOs not linked: '.$check['lsos_unlinked'].' · service orders not linked: '.$check['service_orders_unlinked']);

        if ($check['clients_without_stage'] > 0) {
            $this->error('Some clients still have no stage.');

            return self::FAILURE;
        }

        $this->info('Every client has a stage.');

        return self::SUCCESS;
    }
}
