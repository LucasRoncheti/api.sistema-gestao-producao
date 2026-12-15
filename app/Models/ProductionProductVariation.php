<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProductionProductVariation extends Model
{
    protected $fillable = ['production_product_id', 'product_variation_id', 'quantity'];

    protected $casts = ['quantity' => 'decimal:4'];

    public function productionProduct(): BelongsTo
    {
        return $this->belongsTo(Products::class);
    }

    public function productVariation(): BelongsTo
    {
        return $this->belongsTo(ProductVariation::class);
    }
}
