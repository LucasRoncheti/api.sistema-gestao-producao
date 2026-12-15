<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProductSupplyComposition extends Model
{
    protected $fillable = ['product_id', 'product_variation_id', 'supply_id', 'supply_variation_id', 'quantity', 'piece_quantity', 'height_cm', 'width_cm', 'pieces'];

    protected $casts = ['quantity' => 'decimal:4', 'piece_quantity' => 'decimal:4', 'height_cm' => 'decimal:2', 'width_cm' => 'decimal:2', 'pieces' => 'array'];

    protected static function booted(): void
    {
        static::creating(function (ProductSupplyComposition $composition) {
            $composition->product_variation_id ??= ProductVariation::query()->where('product_id', $composition->product_id)->where('is_default', true)->value('id');
            $composition->supply_variation_id ??= SupplyVariation::query()->where('supply_id', $composition->supply_id)->where('is_default', true)->value('id');
        });
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(ProdutoVhsys::class, 'product_id');
    }

    public function supply(): BelongsTo
    {
        return $this->belongsTo(Supply::class);
    }

    public function productVariation(): BelongsTo
    {
        return $this->belongsTo(ProductVariation::class);
    }

    public function supplyVariation(): BelongsTo
    {
        return $this->belongsTo(SupplyVariation::class);
    }
}
