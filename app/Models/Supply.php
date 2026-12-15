<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Schema;

class Supply extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'category_id',
        'subcategory_id',
        'name',
        'description',
        'unit_measure',
        'dimension_unit', 'stock_unit_quantity', 'sheet_height_cm', 'sheet_width_cm', 'physical_type', 'physical_type_label',
        'thumbnail_path',
        'current_stock',
        'minimum_stock',
        'status',
    ];

    protected $casts = [
        'current_stock' => 'decimal:4',
        'minimum_stock' => 'decimal:4',
        'stock_unit_quantity' => 'decimal:4', 'sheet_height_cm' => 'decimal:2', 'sheet_width_cm' => 'decimal:2',
    ];

    protected static function booted(): void
    {
        static::created(function (Supply $supply) {
            if (Schema::hasTable('supply_variations')) {
                $supply->variations()->create([
                    'name' => 'Padrão', 'unit_measure' => $supply->unit_measure,
                    'current_stock' => $supply->current_stock ?? 0, 'minimum_stock' => $supply->minimum_stock ?? 0,
                    'status' => $supply->status ?? 'active', 'thumbnail_path' => $supply->thumbnail_path, 'is_default' => true,
                ]);
            }
        });
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(SupplyCategory::class, 'category_id');
    }

    public function subcategory(): BelongsTo
    {
        return $this->belongsTo(SupplySubcategory::class, 'subcategory_id');
    }

    public function entries(): HasMany
    {
        return $this->hasMany(SupplyEntry::class);
    }

    public function reservations(): HasMany
    {
        return $this->hasMany(StockReservation::class);
    }

    public function variations(): HasMany
    {
        return $this->hasMany(SupplyVariation::class);
    }

    public function manufacturingComponents(): HasMany
    {
        return $this->hasMany(SupplyComposition::class, 'output_supply_id');
    }

    public function usedInManufacturing(): HasMany
    {
        return $this->hasMany(SupplyComposition::class, 'component_supply_id');
    }

    public function productionBatches(): HasMany
    {
        return $this->hasMany(SupplyProductionBatch::class, 'output_supply_id');
    }
}
