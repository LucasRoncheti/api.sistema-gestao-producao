<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Model;

class OperatorAdminNotification extends Model
{
    protected $fillable = ['sender_id', 'recipient_id', 'message', 'viewed_at', 'acknowledged_at'];

    protected function casts(): array
    {
        return ['viewed_at' => 'datetime', 'acknowledged_at' => 'datetime'];
    }

    public function sender(): BelongsTo { return $this->belongsTo(User::class, 'sender_id'); }
    public function recipient(): BelongsTo { return $this->belongsTo(User::class, 'recipient_id'); }
}
