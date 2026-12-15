<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OperatorAdminNotification extends Model
{
    protected $fillable = [
        'sender_id',
        'recipient_id',
        'direction',
        'message',
        'response_type',
        'response_value',
        'stage_id',
        'stage_name',
        'notification_template_id',
        'viewed_at',
        'acknowledged_at',
        'responded_by_collaborator_id',
        'responded_by_collaborator_name',
    ];

    protected function casts(): array
    {
        return ['viewed_at' => 'datetime', 'acknowledged_at' => 'datetime'];
    }

    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sender_id');
    }

    public function recipient(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recipient_id');
    }

    public function stage(): BelongsTo
    {
        return $this->belongsTo(Stage::class);
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(NotificationTemplate::class, 'notification_template_id');
    }

    public function respondingCollaborator(): BelongsTo
    {
        return $this->belongsTo(Collaborator::class, 'responded_by_collaborator_id');
    }
}
