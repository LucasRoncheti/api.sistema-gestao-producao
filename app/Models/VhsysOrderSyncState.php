<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class VhsysOrderSyncState extends Model
{
    protected $fillable = ['full_scan_completed_at'];

    protected function casts(): array
    {
        return ['full_scan_completed_at' => 'datetime'];
    }

    public static function current(): self
    {
        return self::query()->firstOrCreate([]);
    }
}
