<?php

namespace App\Models;

use App\Support\WasteCategories;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Collection extends Model
{
    public const MATERIALS = [
        'paper_kg' => 'Paper',
        'metal_kg' => 'Metal',
        'plastic_kg' => 'Plastic',
        'furniture_kg' => 'Furniture',
        'ewaste_kg' => 'E-Waste',
        'other_kg' => 'Other',
    ];

    protected $fillable = [
        'job_order_id',
        'recorded_by',
        'entity_name',
        'county',
        'commission',
        'lot',
        'category',
        'subcategory',
        'quantity',
        'unit',
        'description',
        'user_id',
        'ministry_id',
        'state_department_id',
        'institution_id',
        'state_corporation_id',
        'lso_id',
        'service_order_id',
        'relationship_manager',
        'state_department',
        'department_agency',
        'location_office',
        'contact_person_name',
        'contact_person_number',
        'paper_kg',
        'metal_kg',
        'plastic_kg',
        'furniture_kg',
        'ewaste_kg',
        'other_material_name',
        'other_kg',
        'collection_date',
        'collected_by',
    ];

    protected $casts = [
        'lot' => 'integer',
        'quantity' => 'float',
        'paper_kg' => 'float',
        'metal_kg' => 'float',
        'plastic_kg' => 'float',
        'furniture_kg' => 'float',
        'ewaste_kg' => 'float',
        'other_kg' => 'float',
        'collection_date' => 'date',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function ministry(): BelongsTo
    {
        return $this->belongsTo(GovernmentEntity::class, 'ministry_id')->withTrashed();
    }

    public function stateDepartmentEntity(): BelongsTo
    {
        return $this->belongsTo(GovernmentEntity::class, 'state_department_id')->withTrashed();
    }

    public function institution(): BelongsTo
    {
        return $this->belongsTo(GovernmentEntity::class, 'institution_id')->withTrashed();
    }

    public function stateCorporation(): BelongsTo
    {
        return $this->belongsTo(StateCorporation::class)->withTrashed();
    }

    /**
     * The LSO created alongside this collection, when it's a Lot 1
     * (Sale) submission recorded with LSO details - reference number,
     * value and document all live on the Lso row itself. Null for Lot 2
     * (Disposal), which has no monetary value.
     */
    public function lso(): BelongsTo
    {
        return $this->belongsTo(Lso::class);
    }

    /**
     * The pricing overlay for this Collection when it's a lot recorded
     * under a financial LSO - see LsoLot's docblock.
     */
    /**
     * Lot 2: the client's service order (and its document) this collection was done under.
     */
    public function serviceOrder(): BelongsTo
    {
        return $this->belongsTo(ServiceOrder::class);
    }

    public function lsoLot(): HasOne
    {
        return $this->hasOne(LsoLot::class);
    }

    /**
     * Pre-Lot submissions (the 1 historical row) only ever had the flat
     * material columns; everything entered through the new form has lot
     * set instead. Kept so old data keeps rendering correctly.
     */
    public function isLegacyMaterialEntry(): bool
    {
        return $this->lot === null;
    }

    public function totalKg(): float
    {
        return $this->paper_kg + $this->metal_kg + $this->plastic_kg
            + $this->furniture_kg + $this->ewaste_kg + $this->other_kg;
    }

    public function lotLabel(): ?string
    {
        return WasteCategories::lotLabel($this->lot);
    }

    public function categoryLabel(): ?string
    {
        return WasteCategories::categoryLabel($this->lot, $this->category);
    }

    public function subcategoryLabel(): ?string
    {
        return WasteCategories::subcategoryLabel($this->lot, $this->category, $this->subcategory);
    }

    public function unitLabel(): ?string
    {
        return WasteCategories::unitLabel($this->unit);
    }
}
