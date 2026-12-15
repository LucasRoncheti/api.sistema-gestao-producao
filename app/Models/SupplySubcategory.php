<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SupplySubcategory extends Model
{
    use HasFactory;

    protected $fillable = ['category_id', 'name', 'description', 'status'];

    public function category(): BelongsTo
    {
        return $this->belongsTo(SupplyCategory::class, 'category_id');
    }

    public function supplies(): HasMany
    {
        return $this->hasMany(Supply::class, 'subcategory_id');
    }
}
