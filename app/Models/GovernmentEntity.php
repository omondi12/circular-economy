<?php

namespace App\Models;

use App\Services\PipelineBackfill;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class GovernmentEntity extends Model
{
    /** Archived (2026-11-30): an approved delete request soft-deletes the client; only an admin hard-deletes. */
    use SoftDeletes;

    /**
     * Every client has a pipeline stage (2026-11-30): a new client starts with an opportunity at Prospecting, lot to
     * be confirmed.
     */
    protected static function booted(): void
    {
        static::created(fn (self $client) => app(PipelineBackfill::class)->ensureOpportunity($client));
    }

    public function reports(): HasMany
    {
        return $this->hasMany(ClientReport::class);
    }

    public function opportunities(): HasMany
    {
        return $this->hasMany(Opportunity::class, 'government_entity_id');
    }

    public const LEVEL_MINISTRY = 1;

    public const LEVEL_STATE_DEPARTMENT = 2;

    public const LEVEL_INSTITUTION = 3;

    protected $fillable = ['parent_id', 'name', 'type', 'level', 'status', 'assigned_rm_id', 'contact_person_name', 'contact_person_phone'];

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id')->withTrashed();
    }

    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    public function collections(): HasMany
    {
        return $this->hasMany(Collection::class, 'ministry_id');
    }

    public function assignedRm(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_rm_id');
    }

    public function scopeMinistries($query)
    {
        return $query->where('level', self::LEVEL_MINISTRY);
    }

    /**
     * Same supervisor scoping as StateCorporation::scopeVisibleTo - a
     * supervisor manages only ministries assigned to their own RMs, or
     * still unassigned. Admins are unrestricted.
     */
    public function scopeVisibleTo($query, User $viewer)
    {
        if (! $viewer->isSupervisor()) {
            return $query;
        }

        $rmIds = $viewer->rms()->pluck('id');
        $orphanedRmIds = User::orphanedRms()->pluck('id');

        return $query->where(function ($q) use ($rmIds, $orphanedRmIds) {
            $q->whereIn('assigned_rm_id', $rmIds)
                ->orWhereNull('assigned_rm_id')
                ->orWhereIn('assigned_rm_id', $orphanedRmIds);
        });
    }
}
