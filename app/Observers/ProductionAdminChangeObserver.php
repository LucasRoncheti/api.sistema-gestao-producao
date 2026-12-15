<?php

namespace App\Observers;

use App\Models\Orders;
use App\Models\ProductionChangeAlert;
use App\Models\Products;
use App\Models\StageQueue;
use Illuminate\Database\Eloquent\Model;

class ProductionAdminChangeObserver
{
    private const ORDER_FIELDS = [
        'client_name' => 'Cliente',
        'order_notes' => 'Observação interna',
        'vhsys_order_notes' => 'Observação VHSYS',
        'production_priority' => 'Prioridade',
        'admin_paused' => 'Pausa administrativa',
        'admin_pause_reason' => 'Motivo da pausa',
        'invoice_issued' => 'Nota fiscal emitida',
        'carrier_name' => 'Transportadora',
    ];

    private const PRODUCT_FIELDS = [
        'product_description' => 'Produto',
        'product_quantity' => 'Quantidade',
        'product_notes' => 'Observação do item',
        'stage_queue_id' => 'Fila de produção',
        'admin_paused' => 'Pausa administrativa',
        'admin_pause_reason' => 'Motivo da pausa',
        'product_image_url' => 'Imagem',
        'is_removed' => 'Item removido',
    ];

    public function updated(Model $model): void
    {
        $user = auth()->user();
        if (! $user || $user->role !== 'admin') {
            return;
        }

        $fields = $model instanceof Orders ? self::ORDER_FIELDS : self::PRODUCT_FIELDS;
        $changes = [];

        foreach ($fields as $field => $label) {
            if (! $model->wasChanged($field)) {
                continue;
            }

            $changes[] = [
                'field' => $field,
                'label' => $label,
                'before' => $this->displayValue($field, $model->getOriginal($field)),
                'after' => $this->displayValue($field, $model->getAttribute($field)),
            ];
        }

        if ($changes === []) {
            return;
        }

        $isProduct = $model instanceof Products;
        ProductionChangeAlert::query()->create([
            'order_id' => (string) $model->order_id,
            'product_id' => $isProduct ? $model->id : null,
            'subject' => $isProduct ? (string) $model->product_description : 'Dados do pedido',
            'changes' => $changes,
            'changed_by' => $user->id,
        ]);
    }

    private function displayValue(string $field, mixed $value): string
    {
        if ($value === null || $value === '') {
            return 'Não informado';
        }

        if ($field === 'stage_queue_id') {
            return StageQueue::query()->whereKey($value)->value('queue_name') ?? 'Fila não encontrada';
        }

        if (in_array($field, ['admin_paused', 'invoice_issued', 'is_removed'], true)) {
            return filter_var($value, FILTER_VALIDATE_BOOL) ? 'Sim' : 'Não';
        }

        return mb_strimwidth((string) $value, 0, 300, '…');
    }
}
