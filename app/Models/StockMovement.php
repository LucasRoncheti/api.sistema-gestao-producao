<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class StockMovement extends Model
{
    protected $fillable = [
        'item_type',
        'item_id',
        'supply_variation_id',
        'product_variation_id',
        'production_product_id',
        'movement_type',
        'quantity',
        'previous_stock',
        'new_stock',
        'note',
        'user_id',
        'supply_production_batch_id',
    ];

    protected $casts = [
        'quantity' => 'decimal:4',
        'previous_stock' => 'decimal:4',
        'new_stock' => 'decimal:4',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function entry(): HasOne
    {
        return $this->hasOne(SupplyEntry::class);
    }

    public function productionBatch(): BelongsTo
    {
        return $this->belongsTo(SupplyProductionBatch::class, 'supply_production_batch_id');
    }

    public function supplyVariation(): BelongsTo
    {
        return $this->belongsTo(SupplyVariation::class);
    }

    public function productVariation(): BelongsTo
    {
        return $this->belongsTo(ProductVariation::class);
    }
}
