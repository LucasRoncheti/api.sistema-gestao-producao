<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StockReservation extends Model
{
    protected $fillable = [
        'production_product_id',
        'production_product_variation_id',
        'catalog_product_id',
        'product_variation_id',
        'supply_id',
        'supply_variation_id',
        'quantity',
        'status',
        'reserved_by',
        'consumed_by',
        'reserved_at',
        'consumed_at',
        'released_at',
    ];

    protected $casts = [
        'quantity' => 'decimal:4',
        'reserved_at' => 'datetime',
        'consumed_at' => 'datetime',
        'released_at' => 'datetime',
    ];

    public function productionProduct(): BelongsTo
    {
        return $this->belongsTo(Products::class, 'production_product_id');
    }

    public function catalogProduct(): BelongsTo
    {
        return $this->belongsTo(ProdutoVhsys::class, 'catalog_product_id');
    }

    public function supply(): BelongsTo
    {
        return $this->belongsTo(Supply::class);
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
