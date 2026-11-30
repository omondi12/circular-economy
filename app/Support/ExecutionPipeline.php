<?php

namespace App\Support;

/**
 * Execution (2026-11-30, Prompt v2 section 8): what happens after sales hands over an approved job order, owned by
 * the Execution Managers and the Head of Operations. Each lot has its stages; Finance is a handoff, not an execution
 * measure. Some stages need a document or a record before the job order can leave them.
 */
class ExecutionPipeline
{
    public const RECEIVED = 'received';

    public const LSO_REGISTERED = 'lso_registered';

    public const AUCTION = 'auction';

    public const COLLECTION = 'collection';

    public const FINANCE_HANDOFF = 'finance_handoff';

    /**
     * Days with no stage movement before a job order in progress counts as stalled.
     */
    public const STALE_DAYS = 14;

    /**
     * @var array<int, array<string, string>>
     */
    public const STAGES = [
        1 => [
            self::RECEIVED => 'Job order received',
            'assessment' => 'Assessment',
            self::LSO_REGISTERED => 'LSO registered',
            self::AUCTION => 'Auction',
            self::FINANCE_HANDOFF => 'Handoff to Finance',
        ],
        2 => [
            self::RECEIVED => 'Job order received',
            'service_provider' => 'Service provider',
            'evaluation' => 'Evaluation',
            self::LSO_REGISTERED => 'LSO registered',
            self::COLLECTION => 'Collection of materials',
            'collection_report' => 'Collection report',
            self::FINANCE_HANDOFF => 'Handoff to Finance',
        ],
    ];

    /**
     * @var array<string, string>
     */
    public const STATUSES = [
        'in_progress' => 'In progress',
        'on_hold' => 'On hold',
        'cancelled' => 'Cancelled',
        'returned_to_sales' => 'Returned to Sales',
        'completed' => 'Completed',
    ];

    /**
     * What a job order needs before it can leave a stage, checked by ExecutionService::move().
     *
     * @var array<string, string>
     */
    public const EXIT_REQUIREMENTS = [
        'assessment' => 'document', // the assessment report
        'service_provider' => 'note', // the provider selected
        'evaluation' => 'note',
        self::LSO_REGISTERED => 'order', // the LSO or service order registered
        self::AUCTION => 'value', // the sale value from the auction
        self::COLLECTION => 'collections', // at least one collection recorded
        'collection_report' => 'document',
    ];

    /**
     * @var array<string, string>
     */
    public const REQUIREMENT_LABELS = [
        'document' => 'Attach the stage document (assessment report or collection report).',
        'note' => 'Write what was decided (provider selected, evaluation results).',
        'order' => 'Register the LSO or service order first.',
        'value' => 'Record the sale value from the auction first.',
        'collections' => 'Record at least one collection first.',
    ];

    /**
     * The sales stages of 27 Nov mapped to execution stages, for job orders made from legacy reports.
     *
     * @var array<string, string>
     */
    public const FROM_LEGACY = [
        'assessment' => 'assessment', 'service_provider' => 'service_provider', 'evaluation' => 'evaluation', 'lso' => self::LSO_REGISTERED,
        'auction' => self::AUCTION, 'collection' => self::COLLECTION, 'collection_report' => 'collection_report', 'finance' => self::FINANCE_HANDOFF,
    ];

    public static function label(int $lot, string $stage): string
    {
        return self::STAGES[$lot][$stage] ?? $stage;
    }

    public static function next(int $lot, string $stage): ?string
    {
        $keys = array_keys(self::STAGES[$lot] ?? []);
        $at = array_search($stage, $keys, true);

        return $at === false ? null : ($keys[$at + 1] ?? null);
    }

    public static function number(int $lot, string $stage): int
    {
        return (int) array_search($stage, array_keys(self::STAGES[$lot] ?? []), true) + 1;
    }
}
