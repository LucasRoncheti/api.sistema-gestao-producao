<?php

namespace App\Policies;

use App\Models\StockSetting;
use App\Models\StockStageList;
use App\Models\User;

class StockPolicy
{
    public function view(User $user): bool
    {
        return StockSetting::current()->userCanView($user);
    }

    public function manage(User $user): bool
    {
        return StockSetting::current()->userCanManage($user);
    }

    public function configure(User $user): bool
    {
        return $user->role === 'admin';
    }

    public function viewStageLists(User $user): bool
    {
        return $user->role === 'admin' || StockSetting::current()->userCanAdjustStageLists($user);
    }

    public function adjustStageList(User $user, StockStageList $list): bool
    {
        return $user->role === 'admin'
            || StockSetting::current()->userCanAdjustStage($user, (int) $list->stage_id);
    }
}
