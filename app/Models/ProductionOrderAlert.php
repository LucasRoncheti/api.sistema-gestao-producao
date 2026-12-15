<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProductionOrderAlert extends Model
{
    protected $fillable = ['order_id', 'detected_at', 'acknowledged_at', 'acknowledged_by'];

    protected $casts = [
        'detected_at' => 'datetime',
        'acknowledged_at' => 'datetime',
    ];
}
