<?php

namespace App\Support;

/**
 * The sales pipeline (2026-11-30, Prompt v2): six stages every opportunity moves through, one status flag, and the
 * outcomes that end or park it. Both lots use the same stages. Execution (assessment, auction, collection...) is no
 * longer part of sales; it starts from an approved job order.
 */
class SalesPipeline
{
    public const PROSPECTING = 'prospecting';

    public const ENGAGEMENT = 'engagement';

    public const PROPOSAL = 'proposal';

    public const NEGOTIATION = 'negotiation';

    public const CONTRACTING = 'contracting';

    public const CLOSING = 'closing';

    public const ACTIVE = 'active';

    public const WAITING_CLIENT = 'waiting_client';

    public const WON = 'won';

    public const NOT_INTERESTED = 'not_interested';

    /**
     * @var array<string, string>
     */
    public const STAGES = [
        self::PROSPECTING => 'Prospecting',
        self::ENGAGEMENT => 'Engagement',
        self::PROPOSAL => 'Proposal and Compliance',
        self::NEGOTIATION => 'Negotiation',
        self::CONTRACTING => 'Contracting',
        self::CLOSING => 'Closing',
    ];

    /**
     * @var array<string, string>
     */
    public const STATUSES = [
        self::ACTIVE => 'Active',
        self::WAITING_CLIENT => 'Waiting on client',
        'waiting_wic' => 'Waiting on WIC',
        'waiting_third_party' => 'Waiting on third party',
        'on_hold' => 'On hold',
    ];

    /**
     * Outcomes end an opportunity (won, lost...) or park it (dormant); an opportunity with none is open.
     *
     * @var array<string, string>
     */
    public const OUTCOMES = [
        self::WON => 'Won',
        'lost' => 'Lost',
        self::NOT_INTERESTED => 'Not interested',
        'dormant' => 'Dormant',
        'duplicate' => 'Duplicate',
        'archived' => 'Archived',
    ];

    /**
     * @var array<int, string>
     */
    public const LOTS = [
        0 => 'Lot to be confirmed',
        1 => 'Lot 1 · Sale of disposal items',
        2 => 'Lot 2 · Disposal services',
    ];

    /**
     * @var array<string, string>
     */
    public const ACTION_TYPES = [
        'call' => 'Call',
        'visit' => 'Visit',
        'send_documents' => 'Send documents',
        'meeting' => 'Meeting',
        'wait' => 'Wait for the client',
    ];

    /**
     * Where a stage change came from, for the stage history.
     *
     * @var array<string, string>
     */
    public const SOURCES = [
        'rm' => 'RM',
        'approval' => 'Approval',
        'admin' => 'Admin override',
        'system' => 'System',
        'migration' => 'Migration',
    ];

    /**
     * The 14 old Negotiation sub-stages mapped to the new model (Prompt v2, section 5): stage, status, and whether
     * the RM should review the stage. "Awaiting response" keeps the stage of the client's previous report (null
     * here). "Not interested" is an outcome.
     *
     * @var array<string, array{stage: ?string, status: string, review?: bool, go_no_go?: string, outcome?: string}>
     */
    public const LEGACY_SUB_STAGES = [
        'Not yet contacted' => ['stage' => self::PROSPECTING, 'status' => self::ACTIVE],
        'Initial contact attempted' => ['stage' => self::PROSPECTING, 'status' => self::ACTIVE],
        'Initial contact successful' => ['stage' => self::PROSPECTING, 'status' => self::ACTIVE],
        'Relevant contact person identified' => ['stage' => self::PROSPECTING, 'status' => self::ACTIVE],
        'Awaiting response' => ['stage' => null, 'status' => self::WAITING_CLIENT],
        'Meeting requested' => ['stage' => self::ENGAGEMENT, 'status' => self::ACTIVE],
        'Meeting scheduled' => ['stage' => self::ENGAGEMENT, 'status' => self::ACTIVE],
        'Meeting held' => ['stage' => self::ENGAGEMENT, 'status' => self::ACTIVE],
        'Follow-up in progress' => ['stage' => self::ENGAGEMENT, 'status' => self::ACTIVE, 'review' => true],
        'Institution interested' => ['stage' => self::ENGAGEMENT, 'status' => self::ACTIVE],
        'Proposal/information requested' => ['stage' => self::PROPOSAL, 'status' => self::ACTIVE],
        'Proceed or not' => ['stage' => self::PROPOSAL, 'status' => self::ACTIVE, 'go_no_go' => 'pending'],
        'Negotiation completed' => ['stage' => self::CONTRACTING, 'status' => self::ACTIVE],
        'Not interested' => ['stage' => self::ENGAGEMENT, 'status' => self::ACTIVE, 'outcome' => self::NOT_INTERESTED],
    ];

    /**
     * Report main stages from 27 Nov that belong to execution now: a client reported at one has in effect been won.
     *
     * @var list<string>
     */
    public const LEGACY_EXECUTION_STAGES = ['assessment', 'service_provider', 'evaluation', 'lso', 'auction', 'collection', 'collection_report', 'finance'];

    /**
     * The new stage, status and flags for a legacy report position (main stage + sub-stage).
     *
     * @return array{stage: ?string, status: string, review: bool, go_no_go: ?string, outcome: ?string, execution: ?string}
     */
    public static function fromLegacy(?string $mainStage, string $subStage): array
    {
        $mainStage ??= 'negotiation';
        $result = ['stage' => null, 'status' => self::ACTIVE, 'review' => false, 'go_no_go' => null, 'outcome' => null, 'execution' => null];

        if (in_array($mainStage, self::LEGACY_EXECUTION_STAGES, true)) {
            return ['stage' => self::CLOSING, 'outcome' => self::WON, 'execution' => $mainStage] + $result;
        }

        if ($mainStage === 'contracting') {
            return ['stage' => $subStage === 'Contracting closed' ? self::CLOSING : self::CONTRACTING] + $result;
        }

        $map = self::LEGACY_SUB_STAGES[$subStage] ?? null;

        if ($map === null) {
            // An unknown sub-stage: start at Prospecting and ask the RM to check
            return ['stage' => self::PROSPECTING, 'review' => true] + $result;
        }

        return [
            'stage' => $map['stage'],
            'status' => $map['status'],
            'review' => $map['review'] ?? false,
            'go_no_go' => $map['go_no_go'] ?? null,
            'outcome' => $map['outcome'] ?? null,
        ] + $result;
    }
}
