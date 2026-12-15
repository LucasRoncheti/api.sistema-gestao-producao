<?php

namespace App\Services\Stock;

use App\Models\Logs;
use App\Models\StockMovement;
use App\Models\StockReservation;
use App\Models\Supply;
use App\Models\SupplyComposition;
use App\Models\SupplyProductionBatch;
use App\Models\SupplyVariation;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SupplyManufacturingService
{
    public function updateComposition(Supply $outputSupply, array $items, ?User $user): Collection
    {
        return DB::transaction(function () use ($outputSupply, $items, $user) {
            $output = Supply::query()->lockForUpdate()->findOrFail($outputSupply->id);
            $componentIds = collect($items)->pluck('supply_id')->map(fn ($id) => (int) $id);

            if ($componentIds->contains($output->id)) {
                throw ValidationException::withMessages([
                    'items' => 'Um insumo não pode usar ele mesmo como componente.',
                ]);
            }

            $components = Supply::query()
                ->whereIn('id', $componentIds)
                ->get()
                ->keyBy('id');

            if ($components->count() !== $componentIds->count() || $components->contains(fn (Supply $supply) => $supply->status !== 'active')) {
                throw ValidationException::withMessages([
                    'items' => 'Todos os componentes precisam existir e estar ativos.',
                ]);
            }

            $output->manufacturingComponents()->delete();

            foreach ($componentIds as $componentId) {
                if ($this->hasDependencyPath($componentId, $output->id)) {
                    throw ValidationException::withMessages([
                        'items' => "A composição criaria um ciclo envolvendo {$components->get($componentId)->name}.",
                    ]);
                }
            }

            foreach ($items as $item) {
                $component = $components->get((int) $item['supply_id']);
                $variationId = $item['supply_variation_id'] ?? null;
                if (! $variationId) {
                    if ($component->variations()->where('status', 'active')->count() > 1) {
                        throw ValidationException::withMessages(['items' => "Selecione uma variação para {$component->name}."]);
                    }
                    $variationId = $component->variations()->where('is_default', true)->value('id');
                }
                if (! SupplyVariation::query()->whereKey($variationId)->where('supply_id', $component->id)->where('status', 'active')->exists()) {
                    throw ValidationException::withMessages(['items' => "A variação de {$component->name} é inválida."]);
                }
                $output->manufacturingComponents()->create([
                    'component_supply_id' => (int) $item['supply_id'],
                    'component_supply_variation_id' => $variationId,
                    'output_supply_variation_id' => $output->variations()->where('is_default', true)->value('id'),
                    'quantity_per_unit' => $item['quantity'],
                ]);
            }

            Logs::query()->create([
                'type' => 'update',
                'user' => $user?->name ?? 'Desconhecido',
                'user_id' => $user?->id,
                'message' => sprintf(
                    'Composição de fabricação do insumo #%d (%s) atualizada: %d componente(s).',
                    $output->id,
                    $output->name,
                    count($items)
                ),
            ]);

            return $output->manufacturingComponents()
                ->with(['componentSupply.category', 'componentSupply.subcategory'])
                ->orderBy('id')
                ->get();
        });
    }

    public function manufacture(Supply $outputSupply, float $quantity, ?string $notes, ?User $user): array
    {
        return DB::transaction(function () use ($outputSupply, $quantity, $notes, $user) {
            Supply::query()->lockForUpdate()->findOrFail($outputSupply->id);
            $recipe = SupplyComposition::query()
                ->where('output_supply_id', $outputSupply->id)
                ->with('componentSupply')
                ->orderBy('component_supply_id')
                ->get();

            if ($recipe->isEmpty()) {
                throw ValidationException::withMessages([
                    'quantity' => 'Configure os componentes antes de registrar a fabricação.',
                ]);
            }

            $supplyIds = $recipe->pluck('component_supply_id')
                ->push($outputSupply->id)
                ->unique()
                ->sort()
                ->values();
            $lockedSupplies = Supply::query()
                ->whereIn('id', $supplyIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');
            $output = $lockedSupplies->get($outputSupply->id);

            if (! $output || $output->status !== 'active') {
                throw ValidationException::withMessages([
                    'quantity' => 'O insumo fabricado precisa estar ativo.',
                ]);
            }

            $activeReservations = StockReservation::query()
                ->whereIn('supply_id', $recipe->pluck('component_supply_id'))
                ->where('status', 'active')
                ->lockForUpdate()
                ->get(['supply_id', 'quantity'])
                ->groupBy('supply_id')
                ->map(fn (Collection $reservations) => $reservations->sum('quantity'));
            $snapshot = [];

            foreach ($recipe as $item) {
                $component = $lockedSupplies->get($item->component_supply_id);
                $required = round((float) $item->quantity_per_unit * $quantity, 4);
                $reserved = (float) ($activeReservations->get($component->id) ?? 0);
                $available = (float) $component->current_stock - $reserved;

                if ($component->status !== 'active') {
                    throw ValidationException::withMessages([
                        'quantity' => "O componente {$component->name} está inativo.",
                    ]);
                }

                if ($available < $required) {
                    throw ValidationException::withMessages([
                        'quantity' => sprintf(
                            'Estoque disponível insuficiente de %s. Necessário: %.4f %s; disponível: %.4f %s.',
                            $component->name,
                            $required,
                            $component->unit_measure,
                            max($available, 0),
                            $component->unit_measure
                        ),
                    ]);
                }

                $snapshot[] = [
                    'supply_id' => $component->id,
                    'name' => $component->name,
                    'unit_measure' => $component->unit_measure,
                    'quantity_per_unit' => (float) $item->quantity_per_unit,
                    'quantity_consumed' => $required,
                ];
            }

            $batch = SupplyProductionBatch::query()->create([
                'output_supply_id' => $output->id,
                'quantity_produced' => $quantity,
                'components_snapshot' => $snapshot,
                'notes' => $notes,
                'user_id' => $user?->id,
                'produced_at' => now(),
            ]);

            foreach ($snapshot as $componentSnapshot) {
                $component = $lockedSupplies->get($componentSnapshot['supply_id']);
                $previousStock = (float) $component->current_stock;
                $newStock = $previousStock - $componentSnapshot['quantity_consumed'];
                $component->update(['current_stock' => $newStock]);

                StockMovement::query()->create([
                    'item_type' => 'supply',
                    'item_id' => $component->id,
                    'movement_type' => 'manufacturing_input',
                    'quantity' => $componentSnapshot['quantity_consumed'],
                    'previous_stock' => $previousStock,
                    'new_stock' => $newStock,
                    'note' => "Consumo na fabricação de {$quantity} {$output->unit_measure} de {$output->name}.",
                    'user_id' => $user?->id,
                    'supply_production_batch_id' => $batch->id,
                ]);
            }

            $previousOutputStock = (float) $output->current_stock;
            $newOutputStock = $previousOutputStock + $quantity;
            $output->update(['current_stock' => $newOutputStock]);
            StockMovement::query()->create([
                'item_type' => 'supply',
                'item_id' => $output->id,
                'movement_type' => 'manufacturing_output',
                'quantity' => $quantity,
                'previous_stock' => $previousOutputStock,
                'new_stock' => $newOutputStock,
                'note' => $notes ?: "Entrada por fabricação interna de {$output->name}.",
                'user_id' => $user?->id,
                'supply_production_batch_id' => $batch->id,
            ]);

            Logs::query()->create([
                'type' => 'create',
                'user' => $user?->name ?? 'Desconhecido',
                'user_id' => $user?->id,
                'message' => sprintf(
                    'Fabricação do insumo #%d (%s): %.4f %s, lote interno #%d.',
                    $output->id,
                    $output->name,
                    $quantity,
                    $output->unit_measure,
                    $batch->id
                ),
            ]);

            return [
                'batch' => $batch->fresh(['user', 'movements']),
                'supply' => $output->fresh(['category', 'subcategory']),
            ];
        });
    }

    private function hasDependencyPath(int $fromSupplyId, int $targetSupplyId): bool
    {
        $visited = [];
        $pending = [$fromSupplyId];

        while ($pending !== []) {
            $current = array_pop($pending);
            if ($current === $targetSupplyId) {
                return true;
            }
            if (isset($visited[$current])) {
                continue;
            }

            $visited[$current] = true;
            $dependencies = SupplyComposition::query()
                ->where('output_supply_id', $current)
                ->pluck('component_supply_id')
                ->map(fn ($id) => (int) $id)
                ->all();
            array_push($pending, ...$dependencies);
        }

        return false;
    }
}
