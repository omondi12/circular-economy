<?php

namespace App\Services;

use App\Models\ClientReport;
use App\Models\Collection as WasteCollection;
use App\Models\GovernmentEntity;
use App\Models\JobOrder;
use App\Models\Lso;
use App\Models\LsoPayment;
use App\Models\Opportunity;
use App\Models\StateCorporation;
use App\Models\User;
use App\Support\SalesPipeline;
use InvalidArgumentException;

/**
 * The individual records behind Agent 360's figures (GET /api/agent360/v1/agents/records, docs/agent360-api.md):
 * client reports, LSOs, LSO payments, collections and assigned clients, each with the RM it belongs to.
 *
 * Westport has no regions. A record's county is the best that is known: a collection's own county, or the county of
 * a County Government client ("County Government of Nakuru" -> Nakuru); otherwise null (a national body).
 * Agent 360 maps counties to regions.
 *
 * Record: {id, agent_id, date, title, status, amount, county, region (always null), fields: [{key, label, value, format}]}
 */
class Agent360Records
{
    public const TYPES = ['reports', 'lsos', 'payments', 'collections', 'clients', 'orders', 'supervisors', 'job_orders', 'opportunities'];

    /**
     * @return list<array<string, mixed>>
     *
     * @throws InvalidArgumentException for an unknown type
     */
    public function records(string $type): array
    {
        return match ($type) {
            'reports' => $this->reports(),
            'lsos' => $this->lsos(),
            'payments' => $this->payments(),
            'collections' => $this->collections(),
            'clients' => $this->clients(),
            'orders' => $this->orders(),
            'job_orders' => $this->jobOrders(),
            'opportunities' => $this->opportunities(),
            'supervisors' => $this->supervisors(),
            default => throw new InvalidArgumentException("Unknown record type [{$type}]."),
        };
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function reports(): array
    {
        return ClientReport::query()->with(['client', 'governmentEntity'])->orderBy('id')->get()->map(fn (ClientReport $report) => $this->record(
            id: $report->id,
            agentId: $report->rm_id,
            date: $report->report_date?->toDateString(),
            title: $report->clientName() ?? 'Client #'.($report->state_corporation_id ?? 'ge-'.$report->government_entity_id),
            status: $report->stageLine(),
            amount: null,
            county: self::countyOf($report->client),
            fields: [
                $this->field('client', 'Client', $report->clientName()),
                $this->field('classification', 'Type of client', $report->client?->classification ?? ($report->governmentEntity ? ucfirst(str_replace('_', ' ', $report->governmentEntity->type)) : null)),
                $this->field('engagement', 'Engagement', $report->engagement_type),
                $this->field('contact', 'Contact person', $report->contact_person),
                $this->field('outcome', 'Outcome', $report->outcome),
                $this->field('next', 'Next action', $report->next_action),
                $this->field('follow_up', 'Follow-up date', $report->follow_up_date?->toDateString()),
                $this->field('comments', 'Comments', $report->comments),
            ],
        ))->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function lsos(): array
    {
        return Lso::query()->with(['stateCorporation', 'institution', 'ministry', 'payments'])->orderBy('id')->get()->map(function (Lso $lso) {
            $client = $lso->stateCorporation;
            $confirmed = $lso->payments->where('status', LsoPayment::STATUS_CONFIRMED);

            return $this->record(
                id: $lso->id,
                agentId: $lso->user_id,
                date: $lso->issue_date?->toDateString(),
                title: $lso->reference_number,
                status: $lso->status,
                amount: self::kes($lso->original_amount_minor),
                county: self::countyOf($client),
                fields: [
                    $this->field('customer', 'Customer', $lso->customer_name),
                    $this->field('client', 'Client', $client?->name ?? $lso->institution?->name ?? $lso->ministry?->name),
                    $this->field('description', 'Description', $lso->description),
                    $this->field('value', 'LSO value', self::kes($lso->original_amount_minor), 'money'),
                    $this->field('payments', 'Confirmed payments', $confirmed->count()),
                    $this->field('earned', 'Westport earned', self::kes((int) $confirmed->sum('amount_minor')), 'money'),
                ],
            );
        })->all();
    }

    /**
     * Every order clients have given Westport, for Agent 360's orders dashboard (read only there): sale orders (Lot 1
     * LSOs: the worth of materials Westport takes, and what has been collected and earned on them) and disposal
     * orders (Lot 2 service orders: the client's order for disposal work, priced at the contract rates, and how
     * much of it Finance has confirmed). Ids are "lso-…" and "so-…".
     *
     * @return list<array<string, mixed>>
     */
    private function orders(): array
    {
        // The same rows as WIC's own Orders dashboard (OrderBook), so Agent 360 always shows what WIC shows
        return app(OrderBook::class)->rows()->sortBy('key')->map(fn (array $o) => $this->record(
            id: $o['key'],
            agentId: $o['rm_id'],
            date: $o['date']?->toDateString(),
            title: $o['reference'],
            status: $o['status'],
            amount: self::kes($o['value']),
            county: self::countyOf($o['client_record']),
            fields: [
                $this->field('kind', 'Order type', $o['kind_label']),
                $this->field('customer', 'Customer', $o['customer']),
                $this->field('client', 'Client', $o['client']),
                $this->field('value', 'Order value', self::kes($o['value']), 'money'),
                $this->field('expected', 'Contract-rate revenue', $o['expected'] !== null ? self::kes($o['expected']) : null, 'money'),
                $this->field('received', $o['kind'] === OrderBook::SALE ? 'Collected (confirmed)' : 'Confirmed revenue', self::kes($o['received']), 'money'),
                $this->field('earned', 'Westport earned', self::kes($o['earned']), 'money'),
                $this->field('outstanding', $o['kind'] === OrderBook::SALE ? 'Not yet collected' : 'Not yet confirmed', self::kes((int) $o['outstanding']), 'money'),
                $this->field('items', $o['kind'] === OrderBook::SALE ? 'Payments confirmed' : 'Collections', $o['items'], 'count'),
                $this->field('quantity', 'Quantity', $o['quantity']),
                $this->field('description', $o['kind'] === OrderBook::SALE ? 'Description' : 'Notes', $o['description']),
            ],
        ))->values()->all();
    }

    /**
     * Job orders (2026-11-30, the boss: job orders matter more than LSOs on the dashboards): every job order approved
     * by the Head of Sales, under the RM who sent it, with the client's category (its type) and where it is in
     * execution. Ids are "jo-…"; client_id is the clients record ("sc-…" or "ge-…").
     *
     * @return list<array<string, mixed>>
     */
    private function jobOrders(): array
    {
        $levels = [GovernmentEntity::LEVEL_MINISTRY => 'Ministry', GovernmentEntity::LEVEL_STATE_DEPARTMENT => 'State department', GovernmentEntity::LEVEL_INSTITUTION => 'Institution'];

        return JobOrder::query()->with(['stateCorporation', 'governmentEntity', 'executionManager'])->orderBy('id')->get()->map(function (JobOrder $j) use ($levels) {
            $client = $j->client();
            $category = $client instanceof StateCorporation ? ($client->classification ?: 'State corporation') : ($levels[$client?->level] ?? 'Government body');

            return $this->record(
                id: 'jo-'.$j->id,
                agentId: $j->rm_id,
                date: $j->created_at?->toDateString(),
                title: $client?->name ?? $j->number,
                status: $j->status,
                amount: self::kes((int) $j->value_minor),
                county: $client instanceof StateCorporation ? self::countyOf($client) : null,
                fields: [
                    $this->field('number', 'Job order', $j->number),
                    $this->field('client_id', 'Client id', $j->state_corporation_id ? 'sc-'.$j->state_corporation_id : ($j->government_entity_id ? 'ge-'.$j->government_entity_id : null)),
                    $this->field('category', 'Category', $category),
                    $this->field('lot', 'Lot', $j->lot === 1 ? 'Lot 1 · Sale of disposal items' : 'Lot 2 · Disposal services'),
                    $this->field('stage', 'Execution stage', $j->stageLabel()),
                    $this->field('execution_manager', 'Execution Manager', $j->executionManager?->name ?? ($j->isAccepted() ? null : 'Waiting for the Head of Operations')),
                    $this->field('value', 'Value', self::kes((int) $j->value_minor), 'money'),
                ],
            );
        })->values()->all();
    }

    /**
     * The sales pipeline (2026-12-02, the boss: each RM sees the pipeline of their own clients, in Agent 360 too): every
     * opportunity under the RM who covers its client. The status is the stage while it is open; a closed one became a
     * job order or was dropped. Ids are "op-…"; client_id is the clients record ("sc-…" or "ge-…").
     *
     * @return list<array<string, mixed>>
     */
    private function opportunities(): array
    {
        return Opportunity::query()->with(Opportunity::listRelations())->orderBy('id')->get()->map(function (Opportunity $o) {
            $client = $o->client();
            $outcome = match (true) {
                $o->outcome === null => null,
                $o->outcome === SalesPipeline::WON => 'Became a job order',
                default => 'Dropped',
            };

            return $this->record(
                id: 'op-'.$o->id,
                agentId: $o->ownerRmId(),
                date: ($o->stage_changed_at ?? $o->created_at)?->toDateString(),
                title: $client?->name ?? 'Client removed',
                status: $outcome ?? SalesPipeline::STAGES[$o->stage] ?? $o->stage,
                amount: $o->estimated_value_minor ? self::kes((int) $o->estimated_value_minor) : null,
                county: $client instanceof StateCorporation ? self::countyOf($client) : null,
                fields: [
                    $this->field('stage', 'Stage', SalesPipeline::STAGES[$o->stage] ?? $o->stage),
                    $this->field('outcome', 'Outcome', $outcome ? $outcome.' ('.(SalesPipeline::OUTCOMES[$o->outcome] ?? $o->outcome).')' : null),
                    $this->field('client_id', 'Client id', $o->state_corporation_id ? 'sc-'.$o->state_corporation_id : ($o->government_entity_id ? 'ge-'.$o->government_entity_id : null)),
                    $this->field('lot', 'Lot', SalesPipeline::LOTS[(int) $o->lot] ?? null),
                    $this->field('status', 'Status', $o->outcome === null ? (SalesPipeline::STATUSES[$o->status] ?? null) : null),
                ],
            );
        })->values()->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function payments(): array
    {
        return LsoPayment::query()->with('lso.stateCorporation')->orderBy('id')->get()->map(fn (LsoPayment $payment) => $this->record(
            id: $payment->id,
            agentId: $payment->lso?->user_id,
            date: ($payment->collected_at ?? $payment->created_at)?->toDateString(),
            title: $payment->lso?->reference_number ?? 'LSO payment #'.$payment->id,
            status: $payment->status,
            amount: self::kes($payment->amount_minor),
            county: self::countyOf($payment->lso?->stateCorporation),
            fields: [
                $this->field('customer', 'Customer', $payment->lso?->customer_name),
                $this->field('gross', 'Sale value', $payment->gross_amount_minor !== null ? self::kes($payment->gross_amount_minor) : null, 'money'),
                $this->field('earned', 'Westport earned', self::kes($payment->amount_minor), 'money'),
                $this->field('rm_commission', 'RM commission (10%)', ($c = $payment->rmCommissionMinor()) !== null ? self::kes($c) : null, 'money'),
                $this->field('notes', 'Notes', $payment->notes),
            ],
        ))->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function collections(): array
    {
        return WasteCollection::query()->with('stateCorporation')->orderBy('id')->get()->map(fn (WasteCollection $collection) => $this->record(
            id: $collection->id,
            agentId: $collection->user_id,
            date: $collection->collection_date?->toDateString(),
            title: $collection->entity_name ?? $collection->stateCorporation?->name ?? 'Collection #'.$collection->id,
            status: $collection->lso_id ? 'On an LSO' : 'Recorded',
            amount: $collection->commission !== null ? number_format((float) $collection->commission, 2, '.', '') : null,
            county: self::cleanCounty($collection->county) ?? self::countyOf($collection->stateCorporation),
            fields: [
                $this->field('lot', 'Lot', $collection->lot ? 'Lot '.$collection->lot : null),
                $this->field('category', 'Category', $collection->category),
                $this->field('subcategory', 'Sub-category', $collection->subcategory),
                $this->field('quantity', 'Quantity', $collection->quantity !== null ? rtrim(rtrim(number_format($collection->quantity, 2, '.', ''), '0'), '.').' '.$collection->unit : null),
                $this->field('office', 'Office / location', $collection->location_office),
                $this->field('contact', 'Contact person', $collection->contact_person_name),
                $this->field('commission', 'Commission', $collection->commission !== null ? number_format((float) $collection->commission, 2, '.', '') : null, 'money'),
            ],
        ))->all();
    }

    /**
     * The clients: state corporations and government entities, with their RM or none. Government bodies with no RM
     * are sent too (2026-11-27), for Agent 360's "Unassigned" on the supervisor tracker.
     *
     * @return list<array<string, mixed>>
     */
    private function clients(): array
    {
        // Every client (2026-11-05, the boss: "let all the 676 show"), under whoever covers it, with whether that RM is
        // active, inactive (blocked) or there is none
        $active = User::query()->where('is_active', true)->pluck('id')->flip();
        $corporations = StateCorporation::query()->with('ministry.parent')->orderBy('id')->get()
            ->map(fn (StateCorporation $client) => $this->record(
                id: 'sc-'.$client->id,
                agentId: $rm = $client->effectiveAssignedRmId(),
                date: null,
                title: $client->name,
                status: $client->classification ?? 'State corporation',
                amount: null,
                county: self::countyOf($client),
                fields: [
                    $this->field('type', 'Type of client', $client->classification ?? 'State corporation'),
                    $this->field('ministry', 'Ministry / department', $client->ministry?->name),
                    $this->field('ceo', 'CEO', $client->ceo_name),
                    $this->field('phase', 'Phase', $client->phase ? 'Phase '.$client->phase : null),
                    $this->field('rm_status', 'RM', $rm === null ? 'No RM' : ($active->has($rm) ? 'Active RM' : 'Inactive RM')),
                ],
            ));

        $levels = [GovernmentEntity::LEVEL_MINISTRY => 'Ministry', GovernmentEntity::LEVEL_STATE_DEPARTMENT => 'State department', GovernmentEntity::LEVEL_INSTITUTION => 'Institution'];
        $entities = GovernmentEntity::query()->with('parent')->orderBy('id')->get()
            ->map(fn (GovernmentEntity $entity) => $this->record(
                id: 'ge-'.$entity->id,
                agentId: $entity->assigned_rm_id,
                date: null,
                title: $entity->name,
                status: $levels[$entity->level] ?? 'Government body',
                amount: null,
                county: null,
                fields: [
                    $this->field('type', 'Type of client', $levels[$entity->level] ?? 'Government body'),
                    $this->field('parent', 'Under', $entity->parent?->name),
                    $this->field('contact', 'Contact person', $entity->contact_person_name),
                    $this->field('rm_status', 'RM', $entity->assigned_rm_id === null ? 'No RM' : ($active->has($entity->assigned_rm_id) ? 'Active RM' : 'Inactive RM')),
                ],
            ));

        return $corporations->concat($entities)->values()->all();
    }

    /**
     * Each active supervisor with their area and team, by the boss's allocation rules (RmAllocation): the area's
     * counties (4 or 5), the team's RMs and accounts, and the RMs above 7 accounts. Not an RM's record (agent_id null);
     * Agent 360 matches the supervisor by phone or email.
     *
     * @return list<array<string, mixed>>
     */
    private function supervisors(): array
    {
        $allocation = app(RmAllocation::class);
        $check = $allocation->check();

        return $check['supervisors']->map(function (array $s) use ($check) {
            $team = $check['rms']->filter(fn ($r) => $r['rm']->supervisor_id === $s['supervisor']->id);
            $counties = $s['area']->map(fn (string $name) => self::cleanCounty(preg_replace('/^(the\s+)?county\s+government\s+of\s+/i', '', $name)));

            return $this->record(
                id: 'sup-'.$s['supervisor']->id,
                agentId: null,
                date: null,
                title: $s['supervisor']->name,
                status: $s['area_ok'] ? 'Area within the rules' : 'Area outside the rules',
                amount: null,
                county: null,
                fields: [
                    $this->field('phone', 'Phone', $s['supervisor']->phone_number),
                    $this->field('email', 'Email', $s['supervisor']->email),
                    $this->field('counties', 'Counties in the area', $s['area']->count(), 'count'),
                    $this->field('area', 'Area', $counties->implode(', ')),
                    $this->field('rms', 'RMs in the team', $s['rms'], 'count'),
                    $this->field('accounts', 'Accounts held by the team', $s['accounts'], 'count'),
                    $this->field('rms_over', 'RMs over '.RmAllocation::MAX_ACCOUNTS.' accounts', $s['over'], 'count'),
                    $this->field('rms_empty', 'RMs with no accounts', $team->where('accounts', 0)->count(), 'count'),
                    $this->field('area_elsewhere', 'Area counties held outside the team', $s['area_elsewhere']->implode(', ')),
                    $this->field('outside_area', 'Counties the team holds outside its area', $s['outside_area']->implode(', ')),
                ],
            );
        })->values()->all();
    }

    /**
     * "County Government of Nakuru" -> "Nakuru"; any other client is national (null).
     */
    public static function countyOf(?StateCorporation $client): ?string
    {
        if ($client === null || $client->classification !== 'County Government') {
            return null;
        }

        return self::cleanCounty(preg_replace('/^(the\s+)?county\s+government\s+of\s+/i', '', $client->name));
    }

    private static function cleanCounty(?string $county): ?string
    {
        $county = trim((string) preg_replace('/\s+county$/i', '', trim((string) $county)));

        return $county === '' ? null : $county;
    }

    private static function kes(?int $minor): ?string
    {
        return $minor === null ? null : number_format($minor / 100, 2, '.', '');
    }

    /**
     * @param  list<array<string, mixed>>  $fields
     * @return array<string, mixed>
     */
    private function record(int|string $id, ?int $agentId, ?string $date, string $title, ?string $status, ?string $amount, ?string $county, array $fields): array
    {
        return [
            'id' => (string) $id,
            'agent_id' => $agentId !== null ? (string) $agentId : null,
            'date' => $date,
            'title' => $title,
            'status' => $status !== null ? ucfirst(str_replace('_', ' ', $status)) : null,
            'amount' => $amount,
            'county' => $county,
            'region' => null,
            'fields' => array_values(array_filter($fields, fn (array $f) => $f['value'] !== null && $f['value'] !== '')),
        ];
    }

    /**
     * @return array{key: string, label: string, value: mixed, format: string}
     */
    private function field(string $key, string $label, mixed $value, string $format = 'text'): array
    {
        return ['key' => $key, 'label' => $label, 'value' => $value, 'format' => $format];
    }
}
