<?php

namespace App\Support;

/**
 * Fixed option lists for the daily client engagement report, per the
 * boss's WhatsApp brief (2026-09-02/03). Type of Engagement is trimmed
 * from his checklist (dropped "No activity undertaken" - if nothing
 * happened there's nothing to report). Current Stage is kept close to his
 * suggested pipeline list since it's genuinely useful for tracking
 * progress over time, not one of the fields trimmed for brevity.
 */
class ClientReportOptions
{
    public const ENGAGEMENT_TYPES = [
        'Physical visit',
        'Phone call',
        'Email',
        'WhatsApp / Message',
        'Virtual meeting',
        'Follow-up',
        'Meeting',
        'Tender / portal action',
    ];

    public const STAGES = [
        'Not yet contacted',
        'Initial contact attempted',
        'Initial contact successful',
        'Relevant contact person identified',
        'Awaiting response',
        'Meeting requested',
        'Meeting scheduled',
        'Meeting held',
        'Follow-up in progress',
        'Institution interested',
        'Proposal/information requested',
        'Not interested',
        // Renamed 2026-11-27 (the boss): were "No current opportunity" and "Opportunity completed/closed"
        'Proceed or not',
        'Negotiation completed',
    ];

    public const LOTS = [
        1 => 'Lot 1 · Sale of disposal items',
        2 => 'Lot 2 · Disposal services',
    ];

    private const CONTRACTING = ['Awaiting contract', 'Contract awarded', 'Contracting closed'];

    private const LSO = ['Advertising awaiting', 'Advertising done'];

    private const FINANCE = ['Invoicing done', 'Payment pending', 'Payment completed', 'Financial report on LSO'];

    /**
     * The pipeline of each lot (2026-11-27, the boss): main stages in order, each with its sub-stages. The 14 stages
     * above are the sub-stages of stage 1, Negotiation. A report records the lot, the main stage (key) and the
     * sub-stage (current_stage).
     *
     * @var array<int, array<string, array{label: string, subs: list<string>}>>
     */
    public const PIPELINES = [
        1 => [
            'negotiation' => ['label' => 'Negotiation', 'subs' => self::STAGES],
            'contracting' => ['label' => 'Contracting', 'subs' => self::CONTRACTING],
            'assessment' => ['label' => 'Assessment', 'subs' => ['Disposal list shared', 'Evaluation and assessment done', 'Evaluation and assessment not done']],
            'lso' => ['label' => 'LSO stage', 'subs' => self::LSO],
            'auction' => ['label' => 'Auction', 'subs' => ['Registration of bidders', 'Auction date set', 'Auction done', 'Certificate of sale issued to the successful bidder', 'Auction complete', 'Reporting', 'Reporting completed']],
            'finance' => ['label' => 'Finance', 'subs' => self::FINANCE],
        ],
        2 => [
            'negotiation' => ['label' => 'Negotiation', 'subs' => self::STAGES],
            'contracting' => ['label' => 'Contracting', 'subs' => self::CONTRACTING],
            'service_provider' => ['label' => 'Service provider', 'subs' => ['Provider engagement', 'Provider selection']],
            'evaluation' => ['label' => 'Evaluation', 'subs' => ['Categorization', 'Weighing']],
            'lso' => ['label' => 'LSO stage', 'subs' => self::LSO],
            'collection' => ['label' => 'Collection of materials', 'subs' => ['Collection done', 'Collection not done']],
            'collection_report' => ['label' => 'Collection report', 'subs' => ['Collection report pending', 'Collection report done']],
            'finance' => ['label' => 'Finance', 'subs' => self::FINANCE],
        ],
    ];

    /**
     * Main stages where a document can be attached to the report, with what it is.
     */
    public const DOCUMENT_STAGES = [
        'auction' => 'Auction list',
        'finance' => 'Invoice',
    ];

    /**
     * Every main stage across both lots, in pipeline order: key => label.
     *
     * @return array<string, string>
     */
    public static function mainStages(): array
    {
        $stages = [];
        foreach ([1, 2] as $lot) {
            foreach (self::PIPELINES[$lot] as $key => $stage) {
                $stages[$key] ??= $stage['label'];
            }
        }
        // Finance last, after both lots' delivery stages
        $finance = $stages['finance'];
        unset($stages['finance']);

        return $stages + ['finance' => $finance];
    }

    public static function stageLabel(?string $key): ?string
    {
        return $key === null ? null : (self::mainStages()[$key] ?? $key);
    }

    /**
     * The main stage's number in its lot ("Stage 3"), or null.
     */
    public static function stageNumber(?int $lot, ?string $key): ?int
    {
        $keys = array_keys(self::PIPELINES[$lot ?? 1] ?? []);
        $at = array_search($key, $keys, true);

        return $at === false ? null : $at + 1;
    }

    public static function isValid(int $lot, string $stage, string $sub): bool
    {
        return in_array($sub, self::PIPELINES[$lot][$stage]['subs'] ?? [], true);
    }
}
