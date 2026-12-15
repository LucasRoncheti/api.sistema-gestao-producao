<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class StockSetting extends Model
{
    protected $fillable = ['responsible_stage_id'];

    public function responsibleStage(): BelongsTo
    {
        return $this->belongsTo(Stage::class, 'responsible_stage_id');
    }

    public function responsibleStages(): BelongsToMany
    {
        return $this->belongsToMany(Stage::class, 'stock_setting_stage')
            ->withTimestamps()
            ->orderBy('stage_name');
    }

    public static function current(): self
    {
        return self::query()->firstOrCreate([]);
    }

    public function userCanManage(?User $user): bool
    {
        if (! $user) {
            return false;
        }

        if ($user->role === 'admin') {
            return true;
        }

        if ($user->role !== 'operator') {
            return false;
        }

        $responsibleStageIds = $this->responsibleStages()->pluck('stages.id');

        if ($responsibleStageIds->isEmpty() && $this->responsible_stage_id) {
            $responsibleStageIds = collect([$this->responsible_stage_id]);
        }

        return $responsibleStageIds->isNotEmpty()
            && $user->stages()->whereIn('stages.id', $responsibleStageIds)->exists();
    }
}
