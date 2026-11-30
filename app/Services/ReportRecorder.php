<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\ClientReport;
use App\Models\Contact;
use App\Models\GovernmentEntity;
use App\Models\StateCorporation;
use App\Models\User;
use App\Support\ClientReportOptions;
use App\Support\SalesPipeline;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The structured engagement report (2026-11-30, Prompt v2 section 6). A report is activity: it updates the
 * opportunity's status, last activity, value estimate and next action, but never its stage (stage changes go through
 * OpportunityService::changeStage()). Choosing the lot classifies a "to be confirmed" opportunity. "Not interested"
 * and "propose removal" send a closing or delete request up the approval chain.
 */
class ReportRecorder
{
    public function __construct(private readonly OpportunityService $opportunities, private readonly ApprovalService $approvals) {}

    /**
     * @return array<string, mixed>
     */
    public static function rules(): array
    {
        $waiting = array_keys(array_diff_key(SalesPipeline::STATUSES, [SalesPipeline::ACTIVE => true]));

        return [
            'rm_id' => ['nullable', 'integer', 'exists:users,id'],
            'report_date' => ['required', 'date', 'before_or_equal:today', 'after:'.today()->subYear()->toDateString()],
            'engagement_type' => ['required', Rule::in(ClientReportOptions::ENGAGEMENT_TYPES)],
            'activity_outcome' => ['required', Rule::in(array_keys(SalesPipeline::ACTIVITY_OUTCOMES))],
            'lot' => ['required', 'integer', Rule::in([1, 2])],
            'contact_id' => ['nullable', 'integer', 'exists:contacts,id'],
            'contact_name' => ['nullable', 'string', 'max:255'],
            'contact_role' => ['nullable', 'string', 'max:255'],
            'contact_phone' => ['nullable', 'string', 'max:30'],
            'contact_email' => ['nullable', 'email', 'max:255'],
            'contact_procurement' => ['nullable', 'boolean'],
            'contact_decision_maker' => ['nullable', 'boolean'],
            'outcome' => ['required', 'string', 'min:20', 'max:2000'],
            'procurement_route' => ['nullable', Rule::in(array_keys(SalesPipeline::PROCUREMENT_ROUTES))],
            'committee_status' => ['nullable', Rule::in(array_keys(SalesPipeline::PROGRESS_STATES))],
            'bos_status' => ['nullable', Rule::in(array_keys(SalesPipeline::PROGRESS_STATES))],
            'disposal_plan_status' => ['nullable', Rule::in(array_keys(SalesPipeline::PROGRESS_STATES))],
            'asset_types' => ['nullable', 'string', 'max:255'],
            'rough_quantity' => ['nullable', 'string', 'max:100'],
            'estimated_value' => ['nullable', 'integer', 'min:0'],
            'expected_decision_date' => ['nullable', 'date', 'after_or_equal:report_date'],
            'competitors' => ['nullable', 'string', 'max:255'],
            'documents_sent' => ['nullable', 'array'],
            'documents_sent.*' => [Rule::in(array_keys(SalesPipeline::DOCUMENTS))],
            'documents_requested' => ['nullable', 'array'],
            'documents_requested.*' => [Rule::in(array_keys(SalesPipeline::DOCUMENTS))],
            'document' => ['nullable', 'file', 'max:10240', 'mimes:pdf,jpg,jpeg,png,xls,xlsx,csv,doc,docx'],
            'waiting_on' => ['nullable', Rule::in($waiting)],
            'blocker' => ['nullable', 'string', 'max:500'],
            'needs_help' => ['nullable', 'boolean'],
            'next_action_type' => ['nullable', Rule::in(array_keys(SalesPipeline::ACTION_TYPES))],
            'next_action_due' => ['nullable', 'date'],
            'next_action_note' => ['nullable', 'string', 'max:255'],
            'not_interested' => ['nullable', 'boolean'],
            'not_interested_reason' => ['required_if_accepted:not_interested', 'nullable', Rule::in(array_keys(SalesPipeline::NOT_INTERESTED_REASONS))],
            'revisit_date' => ['required_if_accepted:not_interested', 'nullable', 'date', 'after:today'],
            'propose_removal' => ['nullable', 'boolean'],
            'removal_reason' => ['required_if_accepted:propose_removal', 'nullable', 'string', 'max:1000'],
            'flag_duplicate' => ['nullable', 'boolean'],
            'comments' => ['nullable', 'string', 'max:2000'],
        ];
    }

    /**
     * @param  array<string, mixed>  $data  validated against rules()
     *
     * @throws ValidationException
     */
    public function record(StateCorporation|GovernmentEntity $client, array $data, User $actor, int $rmId, ?UploadedFile $document = null): ClientReport
    {
        return DB::transaction(function () use ($client, $data, $actor, $rmId, $document) {
            $opportunity = $this->opportunities->forClientLot($client, (int) $data['lot'], $actor);
            $closingFlag = ! empty($data['not_interested']) || ! empty($data['propose_removal']);
            $reportDate = Carbon::parse($data['report_date'])->startOfDay();

            if (! $closingFlag && $opportunity->isOpen() && $opportunity->stage !== SalesPipeline::CLOSING && (empty($data['next_action_type']) || empty($data['next_action_due']))) {
                throw ValidationException::withMessages(['next_action_type' => 'Set the next action and its date.']);
            }

            $contact = $this->contact($client, $data, $actor);
            $status = $data['waiting_on'] ?? SalesPipeline::ACTIVE;

            $report = $client->reports()->create([
                'opportunity_id' => $opportunity->id,
                'contact_id' => $contact?->id,
                'rm_id' => $rmId,
                'created_by' => $actor->id,
                'report_date' => $reportDate,
                'engagement_type' => $data['engagement_type'],
                'activity_outcome' => $data['activity_outcome'],
                'contact_person' => $contact?->name,
                'contact_person_phone' => $contact?->phone,
                'outcome' => $data['outcome'],
                'lot' => (int) $data['lot'],
                'stage' => $opportunity->stage,
                'current_stage' => SalesPipeline::STATUSES[$status],
                'next_action' => ! empty($data['next_action_type']) ? trim(SalesPipeline::ACTION_TYPES[$data['next_action_type']].': '.($data['next_action_note'] ?? ''), ': ') : null,
                'follow_up_date' => $data['next_action_due'] ?? null,
                'waiting_on' => $data['waiting_on'] ?? null,
                'needs_help' => (bool) ($data['needs_help'] ?? false),
                'blocker' => $data['blocker'] ?? null,
                'comments' => $data['comments'] ?? null,
                'intel' => array_filter([
                    'procurement_route' => $data['procurement_route'] ?? null,
                    'committee_status' => $data['committee_status'] ?? null,
                    'bos_status' => $data['bos_status'] ?? null,
                    'disposal_plan_status' => $data['disposal_plan_status'] ?? null,
                    'asset_types' => $data['asset_types'] ?? null,
                    'rough_quantity' => $data['rough_quantity'] ?? null,
                    'estimated_value' => $data['estimated_value'] ?? null,
                    'expected_decision_date' => $data['expected_decision_date'] ?? null,
                    'competitors' => $data['competitors'] ?? null,
                    'documents_sent' => $data['documents_sent'] ?? null,
                    'documents_requested' => $data['documents_requested'] ?? null,
                    'flag_duplicate' => ! empty($data['flag_duplicate']) ?: null,
                ], fn ($v) => $v !== null && $v !== []),
                'document_path' => $document?->store('report-documents', 'local'),
                'document_original_filename' => $document?->getClientOriginalName(),
            ]);

            if ($opportunity->isOpen()) {
                $opportunity->fill([
                    'last_activity_at' => now(),
                    'estimated_value_minor' => isset($data['estimated_value']) ? $data['estimated_value'] * 100 : $opportunity->estimated_value_minor,
                    'expected_close_date' => $data['expected_decision_date'] ?? $opportunity->expected_close_date,
                    'review_stage' => false,
                ]);
                if ($status !== $opportunity->status) {
                    $opportunity->moveTo(['status' => $status], 'rm', 'Report of '.$reportDate->format('j M Y'), $actor->id);
                } else {
                    $opportunity->save();
                }
            }

            if (! empty($data['next_action_type']) && ! empty($data['next_action_due'])) {
                $this->opportunities->addNextAction($opportunity, $data['next_action_type'], $data['next_action_due'], $data['next_action_note'] ?? null, User::find($rmId) ?? $actor, $report->id, $reportDate);
            }

            $rm = User::find($rmId) ?? $actor;
            if (! empty($data['not_interested'])) {
                $this->approvals->submit('closing', $client, $opportunity, [
                    'closing_type' => 'not_interested',
                    'reason_label' => SalesPipeline::NOT_INTERESTED_REASONS[$data['not_interested_reason']],
                    'reason' => $data['outcome'],
                    'revisit_date' => $data['revisit_date'],
                    'rm_comments' => 'From the report of '.$reportDate->format('j M Y'),
                ], $rm);
            }
            if (! empty($data['propose_removal'])) {
                $this->approvals->submit('delete', $client, $opportunity, ['reason' => $data['removal_reason'], 'rm_comments' => 'Proposed in the report of '.$reportDate->format('j M Y')], $rm);
            }

            AuditLog::record('client.report_logged', $report, [
                'client' => $client->name,
                'report_date' => $reportDate->toDateString(),
                'lot' => $report->lot,
                'stage' => $opportunity->stage,
                'status' => $status,
            ]);

            return $report;
        });
    }

    /**
     * The contact picked, or a new one when a name is typed.
     *
     * @param  array<string, mixed>  $data
     */
    private function contact(StateCorporation|GovernmentEntity $client, array $data, User $actor): ?Contact
    {
        $column = $client instanceof StateCorporation ? 'state_corporation_id' : 'government_entity_id';

        if (! empty($data['contact_id'])) {
            $contact = Contact::where($column, $client->id)->find($data['contact_id']);
            if (! $contact) {
                throw ValidationException::withMessages(['contact_id' => 'Pick one of this client\'s contacts.']);
            }

            return $contact;
        }

        if (empty($data['contact_name'])) {
            return null;
        }

        return Contact::create([
            $column => $client->id,
            'name' => $data['contact_name'],
            'role_title' => $data['contact_role'] ?? null,
            'phone' => $data['contact_phone'] ?? null,
            'email' => $data['contact_email'] ?? null,
            'is_procurement' => (bool) ($data['contact_procurement'] ?? false),
            'is_decision_maker' => (bool) ($data['contact_decision_maker'] ?? false),
            'created_by' => $actor->id,
        ]);
    }
}
