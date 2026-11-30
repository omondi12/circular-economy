<?php

namespace App\Models;

use App\Support\SalesPipeline;
use Database\Factories\OpportunityFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A sales opportunity (2026-11-30): one per client and lot, owning its stage instead of reading it from the latest
 * report. The client is a state corporation or a government entity, never both. Its owner is the client's RM, read
 * live (Assign RMs and Agent 360 move clients), so it is never copied here.
 */
class Opportunity extends Model
{
    /** @use HasFactory<OpportunityFactory> */
    use HasFactory;

    protected $fillable = [
        'state_corporation_id', 'government_entity_id', 'lot', 'stage', 'status', 'outcome', 'go_no_go',
        'outcome_reason', 'revisit_date', 'estimated_value_minor', 'expected_close_date', 'stage_changed_at',
        'last_activity_at', 'won_at', 'review_stage', 'migrated_stage_confidence', 'legacy_stage', 'legacy_execution_stage',
    ];

    /**
     * Exactly one client: a state corporation or a government entity (the database checks it too, on Postgres).
     */
    protected static function booted(): void
    {
        static::saving(function (self $row) {
            if (($row->state_corporation_id === null) === ($row->government_entity_id === null)) {
                throw new \InvalidArgumentException('Exactly one client is required: a state corporation or a government entity.');
            }
        });
    }

    protected function casts(): array
    {
        return [
            'lot' => 'integer',
            'revisit_date' => 'date',
            'expected_close_date' => 'date',
            'stage_changed_at' => 'datetime',
            'last_activity_at' => 'datetime',
            'won_at' => 'datetime',
            'review_stage' => 'boolean',
            'estimated_value_minor' => 'integer',
        ];
    }

    public function stateCorporation(): BelongsTo
    {
        return $this->belongsTo(StateCorporation::class);
    }

    public function governmentEntity(): BelongsTo
    {
        return $this->belongsTo(GovernmentEntity::class);
    }

    public function history(): HasMany
    {
        return $this->hasMany(OpportunityStageHistory::class)->orderBy('created_at')->orderBy('id');
    }

    public function nextActions(): HasMany
    {
        return $this->hasMany(NextAction::class);
    }

    public function reports(): HasMany
    {
        return $this->hasMany(ClientReport::class);
    }

    public function lsos(): HasMany
    {
        return $this->hasMany(Lso::class);
    }

    public function serviceOrders(): HasMany
    {
        return $this->hasMany(ServiceOrder::class);
    }

    public function client(): StateCorporation|GovernmentEntity|null
    {
        return $this->stateCorporation ?? $this->governmentEntity;
    }

    /**
     * The client's RM now: a state corporation's override or its state department's RM; a government entity's own.
     */
    public function ownerRm(): ?User
    {
        return $this->stateCorporation?->effectiveAssignedRm() ?? $this->governmentEntity?->assignedRm;
    }

    /**
     * Needs reassignment: no RM, or an RM whose account is deactivated, or an RM with no supervisor.
     */
    public function needsReassignment(): bool
    {
        $rm = $this->ownerRm();

        return $rm === null || ! $rm->is_active || ($rm->isRm() && $rm->supervisor_id === null);
    }

    public function isOpen(): bool
    {
        return $this->outcome === null;
    }

    public function stageLabel(): string
    {
        return SalesPipeline::STAGES[$this->stage] ?? $this->stage;
    }

    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereNull('outcome');
    }

    /**
     * Move the opportunity and write the change to its stage history and the audit log.
     *
     * @param  array{stage?: string, status?: string, outcome?: ?string}  $to
     */
    public function moveTo(array $to, string $source, ?string $note = null, ?int $userId = null): void
    {
        $from = ['stage' => $this->stage, 'status' => $this->status, 'outcome' => $this->outcome];
        $this->fill($to);

        if ($this->isDirty('stage') || ! $this->stage_changed_at) {
            $this->stage_changed_at = now();
        }
        if ($this->isDirty('outcome') && $this->outcome === SalesPipeline::WON) {
            $this->won_at = now();
        }
        $this->save();

        $this->history()->create([
            'from_stage' => $this->wasRecentlyCreated ? null : $from['stage'],
            'to_stage' => $this->stage,
            'from_status' => $this->wasRecentlyCreated ? null : $from['status'],
            'to_status' => $this->status,
            'outcome' => $this->outcome,
            'user_id' => $userId ?? auth()->id(),
            'source' => $source,
            'note' => $note,
            'created_at' => now(),
        ]);

        AuditLog::record('opportunity.moved', $this, [
            'client' => $this->client()?->name,
            'lot' => $this->lot,
            'from' => $from,
            'to' => ['stage' => $this->stage, 'status' => $this->status, 'outcome' => $this->outcome],
            'source' => $source,
            'note' => $note,
        ]);
    }
}
