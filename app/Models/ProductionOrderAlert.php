<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProductionOrderAlert extends Model
{
    protected $fillable = ['order_id', 'detected_at', 'acknowledged_at', 'acknowledged_by', 'tv_snoozed_until', 'tv_snoozed_by'];

    protected $casts = [
        'detected_at' => 'datetime',
        'acknowledged_at' => 'datetime',
        'tv_snoozed_until' => 'datetime',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(Orders::class, 'order_id', 'order_id');
    }
}
