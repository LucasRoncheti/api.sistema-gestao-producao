<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StageChecklistResponse extends Model
{
    protected $fillable = [
        'submission_id',
        'checklist_item_id',
        'description_snapshot',
        'answer',
    ];

    protected function casts(): array
    {
        return [
            'answer' => 'boolean',
        ];
    }

    public function submission(): BelongsTo
    {
        return $this->belongsTo(StageChecklistSubmission::class, 'submission_id');
    }
}
