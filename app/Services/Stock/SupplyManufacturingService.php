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
    public function updateComposition(Supply $outputSupply, SupplyVariation $outputVariation, array $items, ?User $user): Collection
    {
        return DB::transaction(function () use ($outputSupply, $outputVariation, $items, $user) {
            $output = Supply::query()->lockForUpdate()->findOrFail($outputSupply->id);
            if ($outputVariation->supply_id !== $output->id || $outputVariation->status !== 'active') {
                throw ValidationException::withMessages(['output_supply_variation_id' => 'A variação fabricada é inválida.']);
            }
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

            foreach ($componentIds as $componentId) {
                if ($this->hasDependencyPath($componentId, $output->id)) {
                    throw ValidationException::withMessages([
                        'items' => "A composição criaria um ciclo envolvendo {$components->get($componentId)->name}.",
                    ]);
                }
            }

            $targetVariations = $output->variations()->where('status', 'active')->whereKeyNot($outputVariation->id)->get();
            foreach ($items as &$item) {
                $component = $components->get((int) $item['supply_id']);
                $item = [...$item, ...$this->normalizeComponentValues($component, $item)];
                if (($item['share_with_all_variations'] ?? false) && ! ($item['use_same_values'] ?? true)) {
                    $sharedValues = collect($item['shared_values'] ?? [])->keyBy('target_variation_id');
                    abort_if($targetVariations->pluck('id')->diff($sharedValues->keys()->map(fn ($id) => (int) $id))->isNotEmpty(), 422, 'Informe os valores deste componente para todas as variações ativas do insumo.');
                    $item['shared_values'] = $sharedValues->map(function (array $sharedValue) use ($component, $item) {
                        return [
                            'target_variation_id' => (int) $sharedValue['target_variation_id'],
                            ...$this->normalizeComponentValues($component, [...$item, ...$sharedValue, 'shared_values' => []]),
                        ];
                    })->values()->all();
                }
            }
            unset($item);

            $output->manufacturingComponents()
                ->where('output_supply_variation_id', $outputVariation->id)
                ->delete();

            foreach (array_reverse($items) as $item) {
                $output->manufacturingComponents()->create([
                    'component_supply_id' => (int) $item['supply_id'],
                    'component_supply_variation_id' => $item['supply_variation_id'],
                    'output_supply_variation_id' => $outputVariation->id,
                    'quantity_per_unit' => $item['quantity'],
                    'pieces' => $item['pieces'] ?? null,
                ]);

                if ($item['share_with_all_variations'] ?? false) {
                    $sharedValues = collect($item['shared_values'] ?? [])->keyBy('target_variation_id');
                    foreach ($targetVariations as $targetVariation) {
                        $shared = ($item['use_same_values'] ?? true)
                            ? $item
                            : $sharedValues->get($targetVariation->id);
                        $output->manufacturingComponents()->updateOrCreate(
                            [
                                'output_supply_variation_id' => $targetVariation->id,
                                'component_supply_id' => (int) $item['supply_id'],
                            ],
                            [
                                'component_supply_variation_id' => $shared['supply_variation_id'],
                                'quantity_per_unit' => $shared['quantity'],
                                'pieces' => $shared['pieces'] ?? null,
                            ]
                        );
                    }
                }
            }

            Logs::query()->create([
                'type' => 'update',
                'user' => $user?->name ?? 'Desconhecido',
                'user_id' => $user?->id,
                'message' => sprintf(
                    'Composição de fabricação do insumo #%d (%s), variação #%d (%s), atualizada: %d componente(s).',
                    $output->id,
                    $output->name,
                    $outputVariation->id,
                    $outputVariation->name,
                    count($items)
                ),
            ]);

            return $output->manufacturingComponents()
                ->where('output_supply_variation_id', $outputVariation->id)
                ->with([
                    'componentSupply.category',
                    'componentSupply.subcategory',
                    'componentSupplyVariation',
                    'componentSupply.variations' => fn ($query) => $query->withSum(
                        ['reservations as reserved_stock' => fn ($reservations) => $reservations->where('status', 'active')],
                        'quantity'
                    ),
                ])
                ->orderByDesc('id')
                ->get();
        });
    }

    public function manufacture(Supply $outputSupply, SupplyVariation $outputVariation, float $quantity, ?string $notes, ?User $user, string $outputMovementType = 'manufacturing_output'): array
    {
        return DB::transaction(function () use ($outputSupply, $outputVariation, $quantity, $notes, $user, $outputMovementType) {
            Supply::query()->lockForUpdate()->findOrFail($outputSupply->id);
            $recipe = SupplyComposition::query()
                ->where('output_supply_id', $outputSupply->id)
                ->where('output_supply_variation_id', $outputVariation->id)
                ->with(['componentSupply', 'componentSupplyVariation'])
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

            if (! $output || $output->status !== 'active' || $outputVariation->supply_id !== $output->id || $outputVariation->status !== 'active') {
                throw ValidationException::withMessages([
                    'quantity' => 'O insumo fabricado precisa estar ativo.',
                ]);
            }

            $variationIds = $recipe->pluck('component_supply_variation_id')->filter()->unique()->values();
            $lockedVariations = SupplyVariation::query()
                ->whereIn('id', $variationIds->push($outputVariation->id)->unique())
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');
            $activeReservations = StockReservation::query()
                ->whereIn('supply_variation_id', $variationIds)
                ->where('status', 'active')
                ->lockForUpdate()
                ->get(['supply_variation_id', 'quantity'])
                ->groupBy('supply_variation_id')
                ->map(fn (Collection $reservations) => $reservations->sum('quantity'));
            $legacyReservations = StockReservation::query()
                ->whereNull('supply_variation_id')
                ->whereIn('supply_id', $recipe->pluck('component_supply_id'))
                ->where('status', 'active')
                ->lockForUpdate()
                ->get(['supply_id', 'quantity'])
                ->groupBy('supply_id')
                ->map(fn (Collection $reservations) => $reservations->sum('quantity'));
            $snapshot = [];

            foreach ($recipe as $item) {
                $component = $lockedSupplies->get($item->component_supply_id);
                $componentVariation = $lockedVariations->get($item->component_supply_variation_id);
                $required = round((float) $item->quantity_per_unit * $quantity, 4);
                $reserved = (float) ($activeReservations->get($componentVariation?->id) ?? 0)
                    + (float) ($legacyReservations->get($component->id) ?? 0);
                $available = (float) ($componentVariation?->current_stock ?? 0) - $reserved;

                if ($component->status !== 'active' || ! $componentVariation || $componentVariation->status !== 'active') {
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
                    'supply_variation_id' => $componentVariation->id,
                    'variation_name' => $componentVariation->name,
                    'name' => $component->name,
                    'unit_measure' => $component->unit_measure,
                    'quantity_per_unit' => (float) $item->quantity_per_unit,
                    'quantity_consumed' => $required,
                ];
            }

            $batch = SupplyProductionBatch::query()->create([
                'output_supply_id' => $output->id,
                'output_supply_variation_id' => $outputVariation->id,
                'quantity_produced' => $quantity,
                'components_snapshot' => $snapshot,
                'notes' => $notes,
                'user_id' => $user?->id,
                'produced_at' => now(),
            ]);

            foreach ($snapshot as $componentSnapshot) {
                $component = $lockedSupplies->get($componentSnapshot['supply_id']);
                $componentVariation = $lockedVariations->get($componentSnapshot['supply_variation_id']);
                $previousStock = (float) $componentVariation->current_stock;
                $newStock = $previousStock - $componentSnapshot['quantity_consumed'];
                $componentVariation->update(['current_stock' => $newStock]);
                $component->update(['current_stock' => $component->variations()->sum('current_stock')]);

                StockMovement::query()->create([
                    'item_type' => 'supply',
                    'item_id' => $component->id,
                    'supply_variation_id' => $componentVariation->id,
                    'movement_type' => 'manufacturing_input',
                    'quantity' => $componentSnapshot['quantity_consumed'],
                    'previous_stock' => $previousStock,
                    'new_stock' => $newStock,
                    'note' => "Consumo na fabricação de {$quantity} {$output->unit_measure} de {$output->name}.",
                    'user_id' => $user?->id,
                    'supply_production_batch_id' => $batch->id,
                ]);
            }

            $lockedOutputVariation = $lockedVariations->get($outputVariation->id);
            $previousOutputStock = (float) $lockedOutputVariation->current_stock;
            $newOutputStock = $previousOutputStock + $quantity;
            $lockedOutputVariation->update(['current_stock' => $newOutputStock]);
            $output->update(['current_stock' => $output->variations()->sum('current_stock')]);
            StockMovement::query()->create([
                'item_type' => 'supply',
                'item_id' => $output->id,
                'supply_variation_id' => $lockedOutputVariation->id,
                'movement_type' => $outputMovementType,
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
                'movement' => $batch->movements()->where('item_id', $output->id)->where('supply_variation_id', $outputVariation->id)->firstOrFail(),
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

    private function normalizeComponentValues(Supply $component, array $item): array
    {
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

        $pieces = null;
        $quantity = (float) $item['quantity'];
        if ($component->unit_measure === 'M2' && ! empty($item['pieces'])) {
            $pieces = collect($item['pieces'])->map(fn ($piece) => [
                'height_cm' => (float) $piece['height_cm'],
                'width_cm' => (float) $piece['width_cm'],
                'quantity' => (float) $piece['quantity'],
            ])->values()->all();
            $quantity = round(collect($pieces)->sum(
                fn ($piece) => ($piece['height_cm'] * $piece['width_cm']) / 10000 * $piece['quantity']
            ), 4);
        }

        return [
            'supply_variation_id' => (int) $variationId,
            'quantity' => $quantity,
            'pieces' => $pieces,
        ];
    }
}
