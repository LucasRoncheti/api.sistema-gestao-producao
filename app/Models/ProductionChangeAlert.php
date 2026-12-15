<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProductionChangeAlert extends Model
{
    protected $fillable = [
        'order_id', 'product_id', 'subject', 'changes', 'changed_by',
        'acknowledged_at', 'acknowledged_by',
    ];

    protected $casts = [
        'changes' => 'array',
        'acknowledged_at' => 'datetime',
    ];
}
