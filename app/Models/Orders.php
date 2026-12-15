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
        'order_type',
        'order_source',
        'order_purpose',
        'local_request_key',
        'order_sequence',
        'client_id',
        'client_name',
        'client_address',
        'client_city',
        'client_state',
        'order_notes',
        'vhsys_order_notes',
        'order_date',
        'expected_delivery_date',
        'order_status',
        'external_status',
        'invoice_number',
        'carrier_name',
        'order_total',
        'external_payload',
        'external_synced_at',
        'production_priority',
        'invoice_issued',
        'invoice_issued_at',
        'admin_paused',
        'admin_pause_reason',
        'admin_paused_at',
        'cancelled_at',
        'cancelled_by',
        'cancellation_reason',
    ];

    protected $casts = [
        'invoice_issued' => 'boolean',
        'invoice_issued_at' => 'datetime',
        'admin_paused' => 'boolean',
        'admin_paused_at' => 'datetime',
        'cancelled_at' => 'datetime',
        'order_date' => 'datetime',
        'production_priority' => 'integer',
        'order_total' => 'decimal:2',
        'external_payload' => 'array',
        'external_synced_at' => 'datetime',
    ];

    protected $hidden = ['local_request_key', 'expected_delivery_date'];

    public function isStockOrder(): bool
    {
        return $this->order_type === 'stock';
    }

    // desativa os timestamps automaticos (created_at e updated_at)
    public $timestamps = false;

    public function products(): HasMany
    {
        return $this->hasMany(Products::class, 'order_id', 'order_id');
    }

    public function isCancelled(): bool
    {
        return (string) $this->order_status === 'cancelled' || ! is_null($this->cancelled_at);
    }

    public function isVisibleForOperatorAfterCancellation(): bool
    {
        if (! $this->isCancelled()) {
            return true;
        }

        return $this->cancelled_at && $this->cancelled_at->greaterThanOrEqualTo(now()->subDays(3));
    }
}
