<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Collection;

class StockSetting extends Model
{
    public const PERMISSION_VIEW = 'view';

    public const PERMISSION_EDIT = 'edit';

    public const PERMISSION_STAGE_LIST = 'stage_list';

    protected $fillable = ['responsible_stage_id'];

    public function responsibleStage(): BelongsTo
    {
        return $this->belongsTo(Stage::class, 'responsible_stage_id');
    }

    public function responsibleStages(): BelongsToMany
    {
        return $this->belongsToMany(Stage::class, 'stock_setting_stage')
            ->withPivot('permission', 'can_view', 'can_edit', 'can_stage_list')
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

        $operatorStageId = $this->operatorStageId($user);

        if (! $operatorStageId) {
            return false;
        }

        $responsibleStageIds = $this->stageIdsWithCapability('can_edit', self::PERMISSION_EDIT);

        if ($this->responsibleStages()->count() === 0 && $this->responsible_stage_id) {
            $responsibleStageIds = collect([$this->responsible_stage_id]);
        }

        return $responsibleStageIds->contains($operatorStageId);
    }

    public function userCanView(?User $user): bool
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

        $operatorStageId = $this->operatorStageId($user);

        if (! $operatorStageId) {
            return false;
        }

        $stageIds = $this->stageIdsWithCapability('can_view', self::PERMISSION_VIEW)
            ->merge($this->stageIdsWithCapability('can_edit', self::PERMISSION_EDIT))
            ->unique();

        if ($this->responsibleStages()->count() === 0 && $this->responsible_stage_id) {
            $stageIds = collect([$this->responsible_stage_id]);
        }

        return $stageIds->contains($operatorStageId);
    }

    public function userCanAdjustStageLists(?User $user): bool
    {
        if (! $user || $user->role !== 'operator') {
            return $user?->role === 'admin';
        }

        $operatorStageId = $this->operatorStageId($user);

        return $operatorStageId !== null && $this->responsibleStages()
            ->whereKey($operatorStageId)
            ->where(function ($query) {
                $query->where('stock_setting_stage.can_stage_list', true)
                    ->orWhere('stock_setting_stage.permission', self::PERMISSION_STAGE_LIST);
            })
            ->exists();
    }

    public function userCanAdjustStage(?User $user, int $stageId): bool
    {
        if (! $user || $user->role !== 'operator') {
            return $user?->role === 'admin';
        }

        return $this->operatorStageId($user) === $stageId && $this->responsibleStages()
            ->whereKey($stageId)
            ->where(function ($query) {
                $query->where('stock_setting_stage.can_stage_list', true)
                    ->orWhere('stock_setting_stage.permission', self::PERMISSION_STAGE_LIST);
            })
            ->exists();
    }

    public function operatorStageId(User $user): ?int
    {
        if ($user->role !== 'operator') {
            return null;
        }

        $stageId = $user->stages()
            ->orderBy('stages.id')
            ->value('stages.id');

        return $stageId ? (int) $stageId : null;
    }

    private function stageIdsWithCapability(string $column, string $legacyPermission): Collection
    {
        return $this->responsibleStages()
            ->where(function ($query) use ($column, $legacyPermission) {
                $query->where("stock_setting_stage.{$column}", true)
                    ->orWhere('stock_setting_stage.permission', $legacyPermission);
            })
            ->pluck('stages.id');
    }
}
