<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A person at a client (2026-11-30): name, role, phone and email, flagged when they handle procurement or make the
 * decision. Replaces contacts typed into report notes.
 */
class Contact extends Model
{
    protected $fillable = ['state_corporation_id', 'government_entity_id', 'name', 'role_title', 'phone', 'email', 'is_procurement', 'is_decision_maker', 'created_by'];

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
        return ['is_procurement' => 'boolean', 'is_decision_maker' => 'boolean'];
    }

    public function stateCorporation(): BelongsTo
    {
        return $this->belongsTo(StateCorporation::class)->withTrashed();
    }

    public function governmentEntity(): BelongsTo
    {
        return $this->belongsTo(GovernmentEntity::class)->withTrashed();
    }
}
