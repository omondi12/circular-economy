<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An RM asking the Sales Admin for a job order for one of their clients (2026-12-07, the boss: the Sales Admin fills
 * every job order and uploads its LSO; the RM notifies them here, with a note and the documents they have). Open until
 * the Sales Admin fills the job order (filled, linked to its request) or declines it with a reason.
 */
class JobOrderAsk extends Model
{
    public const STATUSES = ['open' => 'Waiting for the Sales Admin', 'filled' => 'Job order filled in', 'declined' => 'Declined'];

    protected $fillable = [
        'state_corporation_id', 'government_entity_id', 'opportunity_id', 'lot', 'rm_id', 'note', 'attachments', 'status',
        'sales_request_id', 'handled_by', 'handled_at', 'decline_reason',
    ];

    /** @var array<string, mixed> */
    protected $attributes = ['status' => 'open'];

    protected function casts(): array
    {
        return ['lot' => 'integer', 'attachments' => 'array', 'handled_at' => 'datetime'];
    }

    public function stateCorporation(): BelongsTo
    {
        return $this->belongsTo(StateCorporation::class);
    }

    public function governmentEntity(): BelongsTo
    {
        return $this->belongsTo(GovernmentEntity::class);
    }

    public function opportunity(): BelongsTo
    {
        return $this->belongsTo(Opportunity::class);
    }

    public function rm(): BelongsTo
    {
        return $this->belongsTo(User::class, 'rm_id');
    }

    public function handler(): BelongsTo
    {
        return $this->belongsTo(User::class, 'handled_by');
    }

    public function salesRequest(): BelongsTo
    {
        return $this->belongsTo(SalesRequest::class);
    }

    public function client(): StateCorporation|GovernmentEntity|null
    {
        return $this->stateCorporation ?? $this->governmentEntity;
    }

    public function isOpen(): bool
    {
        return $this->status === 'open';
    }

    public function scopeOpen(Builder $query): Builder
    {
        return $query->where('status', 'open');
    }
}
