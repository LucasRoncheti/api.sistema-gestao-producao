<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class NotificationTemplate extends Model
{
    protected $fillable = [
        'created_by',
        'name',
        'message',
        'audience',
        'response_type',
        'weekdays',
        'send_time',
        'starts_on',
        'ends_on',
        'last_dispatched_on',
        'active',
    ];

    protected function casts(): array
    {
        return [
            'weekdays' => 'array',
            'starts_on' => 'date',
            'ends_on' => 'date',
            'last_dispatched_on' => 'date',
            'active' => 'boolean',
        ];
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function recipients(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'notification_template_recipients')
            ->withTimestamps();
    }

    public function notifications(): HasMany
    {
        return $this->hasMany(OperatorAdminNotification::class);
    }
}
