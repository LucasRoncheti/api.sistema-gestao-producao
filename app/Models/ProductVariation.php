<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ProductVariation extends Model
{
    protected $fillable = ['product_id', 'name', 'sku', 'attributes', 'current_stock', 'status', 'thumbnail_path', 'notes', 'is_default'];

    protected $casts = ['attributes' => 'array', 'current_stock' => 'decimal:4', 'is_default' => 'boolean'];

    public function product(): BelongsTo
    {
        return $this->belongsTo(ProdutoVhsys::class, 'product_id');
    }

    public function compositions(): HasMany
    {
        return $this->hasMany(ProductSupplyComposition::class);
    }
}
