<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

class ProdutoVhsys extends Model
{
    use HasFactory, SoftDeletes;

    protected $table = 'produtos_vhsys';

    protected $fillable = [
        'id_vhsys',
        'codigo',
        'nome',
        'descricao',
        'preco_venda',
        'preco_custo',
        'unidade',
        'estoque_informado',
        'categoria',
        'marca',
        'ativo',
        'dados_json',
        'sincronizado_em',
        'stock_type',
        'thumbnail_path',
    ];

    protected $hidden = ['thumbnail_path'];

    protected $appends = ['thumbnail_url'];

    public function getThumbnailUrlAttribute(): ?string
    {
        return $this->thumbnail_path ? Storage::disk('public')->url($this->thumbnail_path) : null;
    }

    protected $casts = [
        'ativo' => 'boolean',
        'dados_json' => 'array',
        'preco_venda' => 'decimal:4',
        'preco_custo' => 'decimal:4',
        'estoque_informado' => 'decimal:4',
        'sincronizado_em' => 'datetime',
        'stock_type' => 'string',
    ];

    protected static function booted(): void
    {
        static::created(function (ProdutoVhsys $product) {
            if (Schema::hasTable('product_variations')) {
                $product->variations()->create([
                    'name' => 'Padrão', 'sku' => $product->codigo, 'current_stock' => $product->estoque_informado ?? 0,
                    'status' => $product->ativo ? 'active' : 'inactive', 'is_default' => true,
                ]);
            }
        });
    }

    public function supplyCompositions(): HasMany
    {
        return $this->hasMany(ProductSupplyComposition::class, 'product_id')
            ->whereHas('productVariation', fn ($query) => $query->where('is_default', true));
    }

    public function variations(): HasMany
    {
        return $this->hasMany(ProductVariation::class, 'product_id');
    }
}
