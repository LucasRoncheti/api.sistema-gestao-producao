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
        'vhsys_order_notes',
        'order_date',
        'order_status',
        'invoice_issued',
        'invoice_issued_at',
        'admin_paused',
        'admin_pause_reason',
        'admin_paused_at',
    ];

    protected $casts = [
        'invoice_issued' => 'boolean',
        'invoice_issued_at' => 'datetime',
        'admin_paused' => 'boolean',
        'admin_paused_at' => 'datetime',
        'order_date' => 'datetime',
    ];

    // desativa os timestamps automaticos (created_at e updated_at)
    public $timestamps = false;

    public function products(): HasMany
    {
        return $this->hasMany(Products::class, 'order_id', 'order_id');
    }
}
