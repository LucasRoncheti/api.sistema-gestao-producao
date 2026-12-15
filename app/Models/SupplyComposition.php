<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SupplyComposition extends Model
{
    protected $fillable = [
        'output_supply_id',
        'output_supply_variation_id',
        'component_supply_id',
        'component_supply_variation_id',
        'quantity_per_unit',
        'pieces',
    ];

    protected $casts = [
        'quantity_per_unit' => 'decimal:4',
        'pieces' => 'array',
    ];

    protected static function booted(): void
    {
        static::creating(function (SupplyComposition $composition) {
            $composition->output_supply_variation_id ??= SupplyVariation::query()->where('supply_id', $composition->output_supply_id)->where('is_default', true)->value('id');
            $composition->component_supply_variation_id ??= SupplyVariation::query()->where('supply_id', $composition->component_supply_id)->where('is_default', true)->value('id');
        });
    }

    public function outputSupply(): BelongsTo
    {
        return $this->belongsTo(Supply::class, 'output_supply_id');
    }

    public function componentSupply(): BelongsTo
    {
        return $this->belongsTo(Supply::class, 'component_supply_id');
    }

    public function outputSupplyVariation(): BelongsTo
    {
        return $this->belongsTo(SupplyVariation::class);
    }

    public function componentSupplyVariation(): BelongsTo
    {
        return $this->belongsTo(SupplyVariation::class);
    }
}
