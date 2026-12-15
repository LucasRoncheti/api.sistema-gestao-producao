<?php

namespace App\Services\Production;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class ProductionAlertReceiptService
{
    public const ORDER = 'order';

    public const CHANGE = 'change';

    public function applyVisibility(Builder $query, string $alertType, string $table, object $user): Builder
    {
        if ($user->role === 'painel') {
            return $query->whereNull("{$table}.acknowledged_at");
        }

        return $query
            ->where(function (Builder $visibility) use ($alertType, $table) {
                $visibility->whereNull("{$table}.acknowledged_at")
                    ->orWhereExists(function (Builder $receipts) use ($alertType, $table) {
                        $receipts->selectRaw('1')
                            ->from('production_alert_receipts')
                            ->where('alert_type', $alertType)
                            ->whereColumn('alert_id', "{$table}.id");
                    });
            })
            ->whereNotExists(function (Builder $receipts) use ($alertType, $table, $user) {
                $receipts->selectRaw('1')
                    ->from('production_alert_receipts')
                    ->where('alert_type', $alertType)
                    ->whereColumn('alert_id', "{$table}.id")
                    ->where('user_id', $user->id);
            });
    }

    public function acknowledge(string $alertType, string $alertTable, array $alertIds, int $userId): int
    {
        return DB::transaction(function () use ($alertType, $alertTable, $alertIds, $userId) {
            $existingIds = DB::table($alertTable)->whereIn('id', $alertIds)->pluck('id');
            $now = now();
            $rows = $existingIds->map(fn ($id) => [
                'alert_type' => $alertType,
                'alert_id' => $id,
                'user_id' => $userId,
                'acknowledged_at' => $now,
            ])->all();

            $inserted = $rows === [] ? 0 : DB::table('production_alert_receipts')->insertOrIgnore($rows);

            DB::table($alertTable)
                ->whereIn('id', $existingIds)
                ->whereNull('acknowledged_at')
                ->update(['acknowledged_at' => $now, 'acknowledged_by' => $userId]);

            return $inserted;
        });
    }
}
