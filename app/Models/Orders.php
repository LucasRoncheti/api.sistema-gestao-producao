<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Orders extends Model
{
    use HasFactory;

    // nome da tabela (opcional, so se nao seguir o padrao)
    protected $table = 'orders';

    // campos que podem ser preenchidos via create() ou update()
    protected $fillable = [
        'order_id',
        'order_sequence',
        'client_id',
        'client_name',
        'order_notes',
        'order_date',
        'order_status',
    ];

    // desativa os timestamps automaticos (created_at e updated_at)
    public $timestamps = false;

    public function products(): HasMany
    {
        return $this->hasMany(Products::class, 'order_id', 'order_id');
    }
}
