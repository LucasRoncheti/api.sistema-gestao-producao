<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class VhsysOrderSyncCandidate extends Model
{
    protected $fillable = [
        'external_order_id',
        'order_sequence',
        'external_status',
        'snapshot',
        'last_checked_at',
    ];

    protected function casts(): array
    {
        return [
            'snapshot' => 'array',
            'last_checked_at' => 'datetime',
        ];
    }
}
