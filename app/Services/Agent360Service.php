<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\ClientReport;
use App\Models\Collection as WasteCollection;
use App\Models\GovernmentEntity;
use App\Models\Lso;
use App\Models\LsoLot;
use App\Models\LsoPayment;
use App\Models\StateCorporation;
use App\Models\User;
use App\Support\PhoneNumber;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * What Agent 360 (the RM register shared with Adam AHB Souq) sees of Westport, through /api/agent360/v1:
 * the RMs and supervisors, the clients assigned to each, their activity, and their logins.
 *
 * Clients = the institutions, organisations and offices assigned to the RM: state corporations plus government
 * entities (ministries, state departments, institutions) whose assigned_rm_id is them. RM commission is the same
 * figure as their own dashboard (RmDashboardController): 10% of what Westport earned on their confirmed
 * Lot 1 payments and Lot 2 lots (RmCommissionService).
 */
class Agent360Service
{
    /**
     * @return list<array{id: string, name: string, phone: ?string, email: string, role: string, supervisor_id: ?string, active: bool}>
     */
    public function agents(): array
    {
        return $this->agentQuery()->orderBy('name')->get()->map(fn (User $user) => $this->present($user))->all();
    }

    /**
     * Figures per RM, keyed by user id (strings).
     *
     * @return array<string, array{clients: int, breakdown: list<array<string, mixed>>, activity: list<array<string, mixed>>}>
     */
    public function metrics(): array
    {
        $count = fn (Builder $query, string $column) => $query->whereNotNull($column)
            ->select($column, DB::raw('count(*) as total'))->groupBy($column)->pluck('total', $column);

        // Each client under whoever covers it: its own RM, else its state department's (as WIC's own pages count)
        $corporations = StateCorporation::query()->with('ministry.parent')->get()
            ->map(fn (StateCorporation $client) => $client->effectiveAssignedRmId())->filter()->countBy();
        $entities = GovernmentEntity::query()->whereNotNull('assigned_rm_id')
            ->select('assigned_rm_id', 'level', DB::raw('count(*) as total'))->groupBy('assigned_rm_id', 'level')->get()
            ->groupBy('assigned_rm_id');
        $reports = $count(ClientReport::query(), 'rm_id');
        $collections = $count(WasteCollection::query(), 'user_id');
        $lsos = Lso::query()->select('user_id', DB::raw('count(*) as total'), DB::raw('coalesce(sum(original_amount_minor), 0) as value_minor'))
            ->groupBy('user_id')->get()->keyBy('user_id');

        // RM commission, exactly as their dashboard: per confirmed payment / lot
        $commission = [];
        LsoPayment::query()->where('status', LsoPayment::STATUS_CONFIRMED)->with('lso:id,user_id')->each(function (LsoPayment $payment) use (&$commission) {
            $rm = $payment->lso?->user_id;
            if ($rm !== null) {
                $commission[$rm]['earned'] = ($commission[$rm]['earned'] ?? 0) + (int) $payment->amount_minor;
                $commission[$rm]['rm'] = ($commission[$rm]['rm'] ?? 0) + (int) $payment->rmCommissionMinor();
            }
        });
        LsoLot::query()->where('status', LsoLot::STATUS_CONFIRMED)->with('collection:id,user_id')->each(function (LsoLot $lot) use (&$commission) {
            $rm = $lot->collection?->user_id;
            if ($rm !== null && $lot->confirmed_revenue_minor !== null) {
                $commission[$rm]['earned'] = ($commission[$rm]['earned'] ?? 0) + (int) $lot->confirmed_revenue_minor;
                $commission[$rm]['rm'] = ($commission[$rm]['rm'] ?? 0) + (int) $lot->rmCommissionMinor();
            }
        });

        $kes = fn (int $minor) => number_format($minor / 100, 2, '.', '');

        return $this->agentQuery()->pluck('id')->mapWithKeys(function (int $id) use ($corporations, $entities, $reports, $collections, $lsos, $commission, $kes) {
            $levels = ($entities[$id] ?? collect())->pluck('total', 'level');
            $breakdown = [
                ['key' => 'state_corporations', 'label' => 'State corporations', 'value' => (int) ($corporations[$id] ?? 0)],
                ['key' => 'ministries', 'label' => 'Ministries', 'value' => (int) ($levels[GovernmentEntity::LEVEL_MINISTRY] ?? 0)],
                ['key' => 'state_departments', 'label' => 'State departments', 'value' => (int) ($levels[GovernmentEntity::LEVEL_STATE_DEPARTMENT] ?? 0)],
                ['key' => 'institutions', 'label' => 'Institutions', 'value' => (int) ($levels[GovernmentEntity::LEVEL_INSTITUTION] ?? 0)],
            ];

            return [(string) $id => [
                // Their clients: state corporations and (2026-11-30, the boss: every client) the ministries, state
                // departments and institutions assigned to them; the breakdown tells them apart
                'clients' => (int) ($corporations[$id] ?? 0) + (int) $levels->sum(),
                'breakdown' => $breakdown,
                'activity' => [
                    ['key' => 'reports', 'label' => 'Client reports', 'value' => (int) ($reports[$id] ?? 0), 'format' => 'count'],
                    ['key' => 'lsos', 'label' => 'LSOs', 'value' => (int) ($lsos[$id]->total ?? 0), 'format' => 'count'],
                    ['key' => 'lso_value', 'label' => 'LSO value', 'value' => $kes((int) ($lsos[$id]->value_minor ?? 0)), 'format' => 'money'],
                    ['key' => 'collections', 'label' => 'Collections', 'value' => (int) ($collections[$id] ?? 0), 'format' => 'count'],
                    ['key' => 'westport_earned', 'label' => 'Westport earned (confirmed)', 'value' => $kes($commission[$id]['earned'] ?? 0), 'format' => 'money'],
                    ['key' => 'rm_commission', 'label' => 'RM commission ('.RmCommissionService::RATE_PERCENT.'%)', 'value' => $kes($commission[$id]['rm'] ?? 0), 'format' => 'money'],
                ],
            ]];
        })->all();
    }

    /**
     * Creates the RM's login with a temporary password. An RM who already has a login (same email or phone) gets
     * that one back instead of a duplicate.
     *
     * @param  array{name: string, phone: string, email: string, supervisor_id?: ?int}  $data
     * @return array{agent: array<string, mixed>, created: bool, temporary_password: ?string}
     */
    public function create(array $data): array
    {
        $email = Str::lower(trim($data['email']));
        $phone = PhoneNumber::normalizeKenyan($data['phone']);

        $existing = User::query()->where('email', $email)->orWhere('phone_number', $phone)->first();

        if ($existing) {
            return ['agent' => $this->present($existing), 'created' => false, 'temporary_password' => null];
        }

        $password = Str::password(12, symbols: false);
        $supervisor = isset($data['supervisor_id']) ? User::where('role', User::ROLE_SUPERVISOR)->find($data['supervisor_id']) : null;

        $user = User::create([
            'name' => trim($data['name']),
            'email' => $email,
            'phone_number' => $phone,
            'password' => $password,
            'role' => User::ROLE_RM,
            'is_active' => true,
            'supervisor_id' => $supervisor?->id,
        ]);

        AuditLog::record('agent360.rm_created', $user, ['name' => $user->name]);

        return ['agent' => $this->present($user), 'created' => true, 'temporary_password' => $password];
    }

    /**
     * Blocks or unblocks an RM's login. Blocking also signs them out (sessions removed, remember token rotated).
     */
    public function setActive(User $user, bool $active): array
    {
        $user->forceFill(['is_active' => $active] + ($active ? [] : ['remember_token' => Str::random(60)]))->save();

        if (! $active && config('session.driver') === 'database') {
            DB::table(config('session.table', 'sessions'))->where('user_id', $user->id)->delete();
        }

        AuditLog::record($active ? 'agent360.rm_activated' : 'agent360.rm_deactivated', $user, ['name' => $user->name]);

        return $this->present($user);
    }

    /**
     * Agent 360 manages the teams (2026-11-04): the RM now reports to this supervisor, or to none.
     *
     * @return array<string, mixed>
     *
     * @throws ValidationException when the user is not an RM or the supervisor is not an active supervisor
     */
    public function setSupervisor(User $rm, ?User $supervisor): array
    {
        if (! $rm->isRm()) {
            throw ValidationException::withMessages(['id' => 'Only an RM is put in a supervisor\'s team.']);
        }
        if ($supervisor && (! $supervisor->isSupervisor() || ! $supervisor->is_active)) {
            throw ValidationException::withMessages(['supervisor_id' => 'That user is not an active supervisor.']);
        }

        $previous = $rm->supervisor?->name;
        $rm->forceFill(['supervisor_id' => $supervisor?->id])->save();
        AuditLog::record('user.supervisor_assigned', $rm, ['rm' => $rm->name, 'previous_supervisor' => $previous, 'new_supervisor' => $supervisor?->name, 'via' => 'Agent 360']);

        return $this->present($rm);
    }

    /**
     * Agent 360 made this RM a supervisor (2026-11-04): they leave any team, keep the clients assigned to them, and
     * their team is the RMs put under them.
     *
     * @return array<string, mixed>
     */
    public function makeSupervisor(User $user): array
    {
        if (! $user->isSupervisor()) {
            $user->forceFill(['role' => User::ROLE_SUPERVISOR, 'supervisor_id' => null])->save();
            AuditLog::record('agent360.rm_made_supervisor', $user, ['name' => $user->name]);
        }

        return $this->present($user);
    }

    /**
     * Agent 360 distributes clients between RMs (2026-11-10): the client with this clients-record id (sc-… a state
     * corporation, ge-… a government entity) is now assigned to this RM or supervisor, who must be active. A state
     * corporation gets its own RM (an override of its state department's); a ministry or state department moves with
     * every client under it that has no override, as WIC's own pages count.
     *
     * @return array{id: string, agent_id: string, previous_agent_id: ?string}
     *
     * @throws ValidationException when the user is blocked
     */
    public function assignClient(string $id, User $rm): array
    {
        $client = match (true) {
            str_starts_with($id, 'sc-') => StateCorporation::query()->find((int) substr($id, 3)),
            str_starts_with($id, 'ge-') => GovernmentEntity::query()->find((int) substr($id, 3)),
            default => null,
        };
        abort_if($client === null, 404, 'No such client.');

        if (! $rm->is_active) {
            throw ValidationException::withMessages(['agent_id' => 'That RM is blocked.']);
        }

        $previous = $client instanceof StateCorporation ? $client->effectiveAssignedRmId() : $client->assigned_rm_id;
        $client->update(['assigned_rm_id' => $rm->id]);
        AuditLog::record('agent360.client_reassigned', $client, ['client' => $client->name, 'previous_rm_id' => $previous, 'new_rm' => $rm->name, 'via' => 'Agent 360']);

        return ['id' => $id, 'agent_id' => (string) $rm->id, 'previous_agent_id' => $previous !== null ? (string) $previous : null];
    }

    /**
     * One RM or supervisor by id; any other user (admin, operations …) is not reachable through the API.
     */
    public function find(string $id): ?User
    {
        return ctype_digit($id) ? $this->agentQuery()->whereKey((int) $id)->first() : null;
    }

    /**
     * @return Builder<User>
     */
    private function agentQuery(): Builder
    {
        // Demo accounts excluded the same way as assignableRms()
        return User::query()->whereIn('role', [User::ROLE_RM, User::ROLE_SUPERVISOR])
            ->where('email', 'not like', '%@demo.amac-circular.local');
    }

    /**
     * @return array{id: string, name: string, phone: ?string, email: string, role: string, supervisor_id: ?string, active: bool}
     */
    private function present(User $user): array
    {
        $phone = PhoneNumber::normalizeKenyan($user->phone_number);

        return [
            'id' => (string) $user->id,
            'name' => $user->name,
            'phone' => preg_match('/^254[17]\d{8}$/', $phone) ? $phone : null,
            'email' => $user->email,
            'role' => $user->role,
            'supervisor_id' => $user->supervisor_id ? (string) $user->supervisor_id : null,
            'active' => (bool) $user->is_active,
        ];
    }
}
