<?php

namespace App\Models;

use App\Support\ClientReportOptions;
use App\Support\SalesPipeline;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ClientReport extends Model
{
    protected $fillable = [
        'state_corporation_id',
        'government_entity_id',
        'opportunity_id',
        'contact_id',
        'rm_id',
        'created_by',
        'report_date',
        'engagement_type',
        'contact_person',
        'contact_person_phone',
        'outcome',
        'lot',
        'stage',
        'current_stage',
        'next_action',
        'follow_up_date',
        'comments',
        'document_path',
        'document_original_filename',
        'activity_outcome',
        'waiting_on',
        'needs_help',
        'blocker',
        'intel',
        'reviewed_at',
        'reviewed_by',
    ];

    protected function casts(): array
    {
        return [
            'report_date' => 'date',
            'follow_up_date' => 'date',
            'lot' => 'integer',
            'intel' => 'array',
            'needs_help' => 'boolean',
            'reviewed_at' => 'datetime',
        ];
    }

    /**
     * Logged on the structured form (2026-11-30): its stage is the opportunity's sales stage and current_stage its
     * status, not one of the old report stages (whose "negotiation" and "contracting" keys share names with sales
     * stages).
     */
    public function isStructured(): bool
    {
        return $this->activity_outcome !== null;
    }

    /**
     * "Negotiation › Meeting held": the main stage and its sub-stage (2026-11-27).
     */
    public function stageLine(): string
    {
        $main = $this->isStructured() ? SalesPipeline::STAGES[$this->stage] ?? $this->stage : ClientReportOptions::stageLabel($this->stage ?? 'negotiation');

        return $main.' › '.$this->current_stage;
    }

    /**
     * "Stage 2 · Contracting", with the lot when known.
     */
    public function stageHeading(): string
    {
        // Reports from 30 Nov carry the opportunity's sales stage
        if ($this->isStructured()) {
            return ($this->lot ? 'Lot '.$this->lot.' · ' : '').'Sales stage '.(SalesPipeline::stageIndex($this->stage) + 1).' · '.SalesPipeline::STAGES[$this->stage];
        }

        $number = ClientReportOptions::stageNumber($this->lot, $this->stage ?? 'negotiation');

        return ($this->lot ? 'Lot '.$this->lot.' · ' : '').($number ? 'Stage '.$number.' · ' : '').ClientReportOptions::stageLabel($this->stage ?? 'negotiation');
    }

    public function reviewComments(): HasMany
    {
        return $this->hasMany(ReportComment::class)->orderBy('created_at');
    }

    public function governmentEntity(): BelongsTo
    {
        return $this->belongsTo(GovernmentEntity::class)->withTrashed();
    }

    /**
     * The client reported on: a state corporation, or (from 2026-11-30) a ministry, state department or institution.
     */
    public function clientRecord(): StateCorporation|GovernmentEntity|null
    {
        return $this->state_corporation_id ? $this->client : $this->governmentEntity;
    }

    public function clientName(): ?string
    {
        return $this->clientRecord()?->name;
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function opportunity(): BelongsTo
    {
        return $this->belongsTo(Opportunity::class);
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(StateCorporation::class, 'state_corporation_id')->withTrashed();
    }

    public function rm(): BelongsTo
    {
        return $this->belongsTo(User::class, 'rm_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Whether an RM can still self-edit this report - 24 hours from when
     * they logged it, not from report_date (a business-meaningful date
     * they can backdate), so the window can't be extended by picking an
     * old report_date (2026-10-09, per the boss). Admin/supervisor edit
     * access is unaffected by this - see ClientReportController's
     * authorizeReportEdit() vs authorizeRmReportEdit().
     */
    public function isWithinRmEditWindow(): bool
    {
        return $this->created_at->copy()->addHours(24)->isFuture();
    }
}
