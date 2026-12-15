<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SupplyProductionBatch extends Model
{
    protected $fillable = [
        'output_supply_id',
        'output_supply_variation_id',
        'quantity_produced',
        'components_snapshot',
        'notes',
        'user_id',
        'produced_at',
    ];

    protected $casts = [
        'quantity_produced' => 'decimal:4',
        'components_snapshot' => 'array',
        'produced_at' => 'datetime',
    ];

    public function outputSupply(): BelongsTo
    {
        return $this->belongsTo(Supply::class, 'output_supply_id');
    }

    public function outputSupplyVariation(): BelongsTo
    {
        return $this->belongsTo(SupplyVariation::class, 'output_supply_variation_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function movements(): HasMany
    {
        return $this->hasMany(StockMovement::class);
    }
}
