<?php

namespace App\Services;

use App\Models\JobOrder;
use App\Models\Opportunity;
use App\Models\OpportunityStageHistory;
use App\Models\SalesRequest;
use App\Support\ExecutionPipeline;
use App\Support\SalesPipeline;
use Illuminate\Support\Carbon;

/**
 * Feed v2 for Agent 360 (2026-11-30, Prompt v2 section 11): the pipeline, stage changes, approvals and job orders,
 * read with GET /api/agent360/v2/records?type=...&since=... Read only and keyed by stable ids, so reading again is
 * safe; "since" returns rows changed after that moment. v1 is unchanged. Fields: docs/agent360-api.md.
 */
class Agent360FeedV2
{
    public const TYPES = ['opportunities', 'stage_history', 'approvals', 'job_orders'];

    /**
     * Rows per response; ask again with "since" set to the last row's updated_at for more.
     */
    public const LIMIT = 1000;

    /**
     * @return list<array<string, mixed>>
     */
    public function records(string $type, ?Carbon $since): array
    {
        return match ($type) {
            'opportunities' => Opportunity::with(Opportunity::listRelations())->when($since, fn ($q) => $q->where('updated_at', '>', $since))
                ->orderBy('updated_at')->limit(self::LIMIT)->get()->map(fn (Opportunity $o) => [
                    'id' => $o->id,
                    'client_id' => $o->state_corporation_id ? 'sc-'.$o->state_corporation_id : 'ge-'.$o->government_entity_id,
                    'client' => $o->client()?->name,
                    'lot' => $o->lot,
                    'stage' => $o->stage,
                    'stage_label' => $o->stageLabel(),
                    'status' => $o->status,
                    'outcome' => $o->outcome,
                    'go_no_go' => $o->go_no_go,
                    'agent_id' => $o->ownerRmId(),
                    'estimated_value_minor' => $o->estimated_value_minor,
                    'stage_changed_at' => $o->stage_changed_at?->toIso8601String(),
                    'last_activity_at' => $o->last_activity_at?->toIso8601String(),
                    'won_at' => $o->won_at?->toIso8601String(),
                    'updated_at' => $o->updated_at?->toIso8601String(),
                ])->all(),
            'stage_history' => OpportunityStageHistory::when($since, fn ($q) => $q->where('created_at', '>', $since))
                ->orderBy('created_at')->orderBy('id')->limit(self::LIMIT)->get()->map(fn (OpportunityStageHistory $h) => [
                    'id' => $h->id, 'opportunity_id' => $h->opportunity_id, 'from_stage' => $h->from_stage, 'to_stage' => $h->to_stage,
                    'from_status' => $h->from_status, 'to_status' => $h->to_status, 'outcome' => $h->outcome, 'source' => $h->source,
                    'user_id' => $h->user_id, 'note' => $h->note, 'created_at' => $h->created_at?->toIso8601String(), 'updated_at' => $h->created_at?->toIso8601String(),
                ])->all(),
            'approvals' => SalesRequest::when($since, fn ($q) => $q->where('updated_at', '>', $since))
                ->orderBy('updated_at')->limit(self::LIMIT)->get()->map(fn (SalesRequest $r) => [
                    'id' => $r->id, 'type' => $r->type, 'status' => $r->status, 'version' => $r->version, 'opportunity_id' => $r->opportunity_id,
                    'agent_id' => $r->submitted_by, 'submitted_at' => $r->submitted_at?->toIso8601String(), 'decided_at' => $r->decided_at?->toIso8601String(),
                    'updated_at' => $r->updated_at?->toIso8601String(),
                ])->all(),
            'job_orders' => JobOrder::when($since, fn ($q) => $q->where('updated_at', '>', $since))
                ->orderBy('updated_at')->limit(self::LIMIT)->get()->map(fn (JobOrder $j) => [
                    'id' => $j->id, 'number' => $j->number, 'opportunity_id' => $j->opportunity_id, 'lot' => $j->lot,
                    'client_id' => $j->state_corporation_id ? 'sc-'.$j->state_corporation_id : 'ge-'.$j->government_entity_id,
                    'agent_id' => $j->rm_id, 'execution_manager_id' => $j->execution_manager_id, 'stage' => $j->stage,
                    'stage_label' => ExecutionPipeline::label($j->lot, $j->stage), 'status' => $j->status, 'value_minor' => $j->value_minor,
                    'progress' => $j->progress(), 'completed_at' => $j->completed_at?->toIso8601String(), 'updated_at' => $j->updated_at?->toIso8601String(),
                ])->all(),
        };
    }

    /**
     * The values a field can take, for the field dictionary.
     *
     * @return array<string, array<string, string>>
     */
    public static function dictionary(): array
    {
        return [
            'stage' => SalesPipeline::STAGES,
            'status' => SalesPipeline::STATUSES,
            'outcome' => SalesPipeline::OUTCOMES,
            'request_status' => SalesRequest::STATUSES,
            'job_order_status' => ExecutionPipeline::STATUSES,
        ];
    }
}
