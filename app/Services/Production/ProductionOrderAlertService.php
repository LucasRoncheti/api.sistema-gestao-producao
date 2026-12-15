<?php

namespace App\Services\Production;

use App\Models\Collaborator;
use App\Models\ProductionOrderAlert;
use App\Models\Stage;
use App\Models\User;
use App\Models\UserStage;
use App\Services\Audit\OperatorActivityLogger;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class ProductionOrderAlertService
{
    public function __construct(
        private readonly ProductionAlertReceiptService $receipts,
        private readonly OperatorActivityLogger $activityLogger,
    ) {}

    public function pending(User $user): Collection
    {
        $this->registerNewOrders();

        if ($user->role === 'operator' && ! $this->canSnooze($user)) {
            return collect();
        }

        $query = DB::table('production_order_alerts as alerts')
            ->join('orders', 'orders.order_id', '=', 'alerts.order_id')
            ->where('orders.order_status', 'in_progress');

        if ($user->role === 'operator' && ! $this->canReceive($user)) {
            // Os demais tablets podem ocultar a TV, mas não possuem ciência individual.
            $query->whereNull('alerts.acknowledged_at');
        } else {
            $this->receipts->applyVisibility($query, ProductionAlertReceiptService::ORDER, 'alerts', $user);
        }

        if ($user->role === 'painel') {
            $query->where(fn ($query) => $query->whereNull('alerts.tv_snoozed_until')
                ->orWhere('alerts.tv_snoozed_until', '<=', now()));
        }

        $stage = $user->role === 'operator' ? $user->stages()->orderBy('stages.id')->first() : null;
        $signer = $stage && $stage->pivot->can_view_new_orders
            ? Collaborator::query()->where('active', true)->find($stage->pivot->new_order_collaborator_id)
            : null;

        return $query
            ->orderBy('alerts.detected_at')
            ->get([
                'alerts.id',
                'alerts.order_id',
                'orders.order_sequence',
                'orders.client_name',
                'alerts.detected_at',
                'alerts.acknowledged_at',
                'alerts.tv_snoozed_until',
            ])->map(fn ($alert) => [
                'id' => (int) $alert->id,
                'order_id' => (string) $alert->order_id,
                'order_number' => '#'.ltrim((string) ($alert->order_sequence ?: $alert->order_id), '#'),
                'client_name' => (string) $alert->client_name,
                'detected_at' => $alert->detected_at,
                'can_acknowledge' => $signer !== null,
                'responsible_collaborator_name' => $signer?->name,
                'tv_snoozed_until' => $alert->acknowledged_at === null && $alert->tv_snoozed_until
                    ? Carbon::parse($alert->tv_snoozed_until)->toISOString() : null,
                'can_snooze' => $user->role !== 'painel' && $alert->acknowledged_at === null
                    && ($alert->tv_snoozed_until === null || now()->gte($alert->tv_snoozed_until)),
            ])->values();
    }

    public function canReceive(object $user): bool
    {
        if (($user->role ?? null) !== 'operator') {
            return true;
        }

        return DB::table('user_stages')
            ->join('stages', 'stages.id', '=', 'user_stages.stage_id')
            ->where('user_id', $user->id)
            ->where('user_stages.active', true)
            ->where('stages.active', true)
            ->where('can_view_new_orders', true)
            ->exists();
    }

    public function canSnooze(User $user): bool
    {
        return $user->role === 'admin' || ($user->role === 'operator' && $user->stages()->exists());
    }

    public function acknowledge(
        array $alertIds,
        User $user,
        ?Collaborator $collaborator = null,
        ?Stage $stage = null,
    ): int {
        return DB::transaction(function () use ($alertIds, $user, $collaborator, $stage): int {
            $association = $user->role === 'operator' && $stage
                ? UserStage::query()->where('user_id', $user->id)->where('stage_id', $stage->id)
                    ->where('active', true)->where('can_view_new_orders', true)
                    ->whereHas('stage', fn ($query) => $query->where('active', true))
                    ->lockForUpdate()->first()
                : null;

            abort_unless(
                $association && $collaborator?->active
                    && (int) $association->new_order_collaborator_id === (int) $collaborator->id,
                403,
                'Somente o colaborador vinculado a este tablet e etapa pode assinar a ciência do pedido.',
            );

            $alerts = ProductionOrderAlert::query()
                ->with('order')
                ->whereIn('id', $alertIds)
                ->whereNotExists(function ($query) use ($user) {
                    $query->selectRaw('1')
                        ->from('production_alert_receipts')
                        ->where('alert_type', ProductionAlertReceiptService::ORDER)
                        ->whereColumn('alert_id', 'production_order_alerts.id')
                        ->where('user_id', $user->id);
                })
                ->lockForUpdate()
                ->get();

            $count = $this->receipts->acknowledge(
                ProductionAlertReceiptService::ORDER,
                'production_order_alerts',
                $alerts->pluck('id')->all(),
                (int) $user->id,
            );

            foreach ($alerts as $alert) {
                $order = $alert->order;
                if (! $order) {
                    continue;
                }

                $orderLabel = '#'.ltrim((string) ($order->order_sequence ?: $order->order_id), '#');
                $this->activityLogger->record(
                    $user,
                    'new_order_acknowledged',
                    "Confirmou ciência do novo pedido {$orderLabel}.",
                    stage: $stage,
                    collaborator: $collaborator,
                    type: 'update',
                    order: $order,
                );
            }

            return $count;
        });
    }

    public function snooze(array $alertIds, User $user): array
    {
        abort_unless($this->canSnooze($user), 403, 'Vincule o operador a uma etapa ativa para ocultar avisos da TV.');

        return DB::transaction(function () use ($alertIds, $user): array {
            $now = now();
            $until = $now->copy()->addHour();
            $alerts = ProductionOrderAlert::query()->with('order')
                ->whereIn('id', $alertIds)->whereNull('acknowledged_at')
                ->whereHas('order', fn ($query) => $query->where('order_status', 'in_progress'))
                ->where(fn ($query) => $query->whereNull('tv_snoozed_until')->orWhere('tv_snoozed_until', '<=', $now))
                ->lockForUpdate()->get();

            ProductionOrderAlert::query()->whereKey($alerts->modelKeys())->update([
                'tv_snoozed_until' => $until, 'tv_snoozed_by' => $user->id,
            ]);

            $stage = $user->role === 'operator' ? $user->stages()->orderBy('stages.id')->first() : null;
            foreach ($alerts as $alert) {
                $this->activityLogger->record(
                    $user,
                    'new_order_tv_snoozed',
                    'Ocultou o aviso de novo pedido da TV por 1 hora, sem registrar ciência.',
                    stage: $stage,
                    type: 'update',
                    order: $alert->order,
                );
            }

            return ['snoozed_count' => $alerts->count(), 'tv_snoozed_until' => $alerts->isEmpty() ? null : $until->toISOString()];
        });
    }

    private function registerNewOrders(): void
    {
        $now = now();
        $rows = DB::table('orders')
            ->where('order_status', 'in_progress')
            ->whereNotExists(function ($query) {
                $query->selectRaw('1')
                    ->from('production_order_alerts')
                    ->whereColumn('production_order_alerts.order_id', 'orders.order_id');
            })
            ->pluck('order_id')
            ->map(fn ($orderId) => [
                'order_id' => $orderId,
                'detected_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ])->all();

        if ($rows !== []) {
            DB::table('production_order_alerts')->insertOrIgnore($rows);
        }
    }
}
