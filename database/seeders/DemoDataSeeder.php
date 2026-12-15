<?php

namespace Database\Seeders;

use App\Models\Collaborator;
use App\Models\CollaboratorFunction;
use App\Models\Orders;
use App\Models\Products;
use App\Models\ProdutoVhsys;
use App\Models\Stage;
use App\Models\StageQueue;
use App\Models\StockSetting;
use App\Models\StockStageList;
use App\Models\Supply;
use App\Models\SupplyCategory;
use App\Models\SupplySubcategory;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class DemoDataSeeder extends Seeder
{
    private const ADMIN_USERS = 4;

    private const OPERATOR_USERS = 36;

    private const PANEL_USERS = 3;

    private const COLLABORATORS = 48;

    private const CATEGORIES = 10;

    private const SUBCATEGORIES_PER_CATEGORY = 3;

    private const SUPPLIES = 120;

    private const CATALOG_PRODUCTS = 100;

    private const ORDERS = 150;

    private const STOCK_MOVEMENTS = 600;

    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            $this->command?->warn('DemoDataSeeder ignorado fora dos ambientes local/testing.');

            return;
        }

        fake()->seed(20260910);

        DB::transaction(function (): void {
            $users = $this->seedUsers();
            $stages = $this->seedStagesAndQueues($users);
            $collaborators = $this->seedCollaborators();
            [$supplies, $supplyVariations] = $this->seedSupplies();
            [$catalogProducts, $productVariations] = $this->seedCatalog($supplies, $supplyVariations);
            [$orders, $productionProducts] = $this->seedProduction($users, $stages, $catalogProducts, $productVariations, $supplies, $supplyVariations);
            $this->seedStock($users, $stages, $collaborators, $supplies, $supplyVariations, $catalogProducts, $productVariations, $productionProducts);
            $this->seedOperationalHistory($users, $stages, $collaborators, $orders, $productionProducts);
        }, 3);
    }

    private function seedUsers(): Collection
    {
        $knownAdmin = User::query()->updateOrCreate(
            ['login' => 'demo.admin@linea.local'],
            ['name' => 'Administrador Demo', 'barcode' => 990000001, 'password' => Hash::make('demo12345'), 'role' => 'admin', 'status' => true],
        );

        $admins = User::factory()->admin()->count(self::ADMIN_USERS - 1)->create();
        $operators = User::factory()->operator()->count(self::OPERATOR_USERS)->create();
        $panels = User::factory()->panel()->count(self::PANEL_USERS)->create();

        return collect([$knownAdmin])->concat($admins)->concat($operators)->concat($panels)->values();
    }

    private function seedStagesAndQueues(Collection $users): Collection
    {
        Stage::factory()->count(3)->create();
        $stages = Stage::query()->where('active', true)->orderBy('id')->get();
        $queues = StageQueue::factory()->count(4)->create();
        $queues = StageQueue::query()->where('active', true)->orderBy('id')->get();
        $now = now();

        foreach ($queues as $queueIndex => $queue) {
            foreach ($stages->take(8) as $position => $stage) {
                DB::table('stage_queue_stages')->updateOrInsert(
                    ['stage_queue_id' => $queue->id, 'stage_id' => $stage->id],
                    ['stage_order' => $position + 1, 'active' => true, 'created_at' => $now, 'updated_at' => $now],
                );
            }

            if ($queueIndex < 3 && $stages->count() >= 4) {
                DB::table('queue_parallel_stages')->updateOrInsert(
                    ['stage_queue_id' => $queue->id, 'stage_id' => $stages[2]->id],
                    ['parallel_start_order' => 3, 'parallel_end_order' => 4, 'active' => true, 'created_at' => $now, 'updated_at' => $now],
                );
            }
        }

        $operators = $users->where('role', 'operator')->values();
        foreach ($operators as $index => $operator) {
            foreach ($stages->slice($index % max(1, $stages->count()), 2) as $stage) {
                DB::table('user_stages')->updateOrInsert(
                    ['user_id' => $operator->id, 'stage_id' => $stage->id],
                    ['active' => true, 'created_at' => $now, 'updated_at' => $now],
                );
            }
        }

        return $stages;
    }

    private function seedCollaborators(): Collection
    {
        $functions = CollaboratorFunction::factory()->count(7)->create();
        $functions = CollaboratorFunction::query()->where('active', true)->get();

        return Collaborator::factory()->count(self::COLLABORATORS)
            ->recycle($functions)
            ->sequence(fn ($sequence) => [
                'function_id' => $functions[$sequence->index % $functions->count()]->id,
                'function' => $functions[$sequence->index % $functions->count()]->name,
            ])->create();
    }

    private function seedSupplies(): array
    {
        $categories = SupplyCategory::factory()->count(self::CATEGORIES)->create();
        $subcategories = collect();
        foreach ($categories as $category) {
            $subcategories->push(...SupplySubcategory::factory()
                ->count(self::SUBCATEGORIES_PER_CATEGORY)
                ->for($category, 'category')->create());
        }

        $supplies = Supply::factory()->count(self::SUPPLIES)
            ->sequence(function ($sequence) use ($categories, $subcategories) {
                $categoryIndex = $sequence->index % $categories->count();
                $subcategoryIndex = ($categoryIndex * self::SUBCATEGORIES_PER_CATEGORY)
                    + (intdiv($sequence->index, $categories->count()) % self::SUBCATEGORIES_PER_CATEGORY);

                return [
                    'category_id' => $categories[$categoryIndex]->id,
                    'subcategory_id' => $subcategories[$subcategoryIndex]->id,
                ];
            })->create();

        foreach ($supplies->take(70) as $index => $supply) {
            $supply->variations()->create([
                'name' => 'Variação Demo '.($index + 1),
                'sku' => 'INS-DEMO-'.$supply->id.'-2',
                'unit_measure' => $supply->unit_measure,
                'attributes' => ['acabamento' => fake()->safeColorName()],
                'current_stock' => fake()->randomFloat(4, 0, 300),
                'minimum_stock' => fake()->randomFloat(4, 0, 30),
                'status' => 'active',
                'is_default' => false,
            ]);
            $supply->update(['current_stock' => $supply->variations()->sum('current_stock')]);
        }

        return [$supplies, DB::table('supply_variations')->orderBy('id')->get()];
    }

    private function seedCatalog(Collection $supplies, Collection $supplyVariations): array
    {
        $products = ProdutoVhsys::factory()->count(self::CATALOG_PRODUCTS)->create();
        foreach ($products->take(60) as $index => $product) {
            $product->variations()->create([
                'name' => 'Acabamento Demo '.($index + 1),
                'sku' => $product->codigo.'-2',
                'attributes' => ['cor' => fake()->safeColorName()],
                'current_stock' => fake()->numberBetween(0, 40),
                'status' => 'active',
                'is_default' => false,
            ]);
        }

        $productVariations = DB::table('product_variations')->orderBy('id')->get();
        foreach ($productVariations->take(220) as $index => $variation) {
            $supplyVariation = $supplyVariations[$index % $supplyVariations->count()];
            DB::table('product_supply_compositions')->updateOrInsert(
                ['product_variation_id' => $variation->id, 'supply_variation_id' => $supplyVariation->id],
                [
                    'product_id' => $variation->product_id,
                    'supply_id' => $supplyVariation->supply_id,
                    'quantity' => fake()->randomFloat(4, 0.1, 8),
                    'pieces' => null,
                    'created_at' => now(),
                    'updated_at' => now(),
                ],
            );
        }

        return [$products, $productVariations];
    }

    private function seedProduction(Collection $users, Collection $stages, Collection $catalogProducts, Collection $productVariations, Collection $supplies, Collection $supplyVariations): array
    {
        $orders = Orders::factory()->count(self::ORDERS)->create();
        $queues = StageQueue::query()->where('active', true)->get();
        $products = collect();
        $operators = $users->where('role', 'operator')->values();
        $completedStageId = DB::table('stage_checklist_items')->value('stage_id');
        $completedStage = $stages->firstWhere('id', $completedStageId) ?? $stages->last();

        foreach ($orders as $orderIndex => $order) {
            $itemCount = 2 + ($orderIndex % 4);
            for ($itemIndex = 0; $itemIndex < $itemCount; $itemIndex++) {
                $catalog = $catalogProducts[($orderIndex + $itemIndex) % $catalogProducts->count()];
                $queue = $queues[($orderIndex + $itemIndex) % $queues->count()];
                $status = $order->order_status === 'done' ? 'done' : ($order->order_status === 'in_progress' ? 'in_progress' : 'pending');
                $stage = $status === 'done' ? $completedStage : $stages[($orderIndex + $itemIndex) % max(1, $stages->count() - 1)];
                $product = Products::factory()->create([
                    'order_id' => $order->order_id,
                    'product_description' => $catalog->nome,
                    'product_status' => $status,
                    'current_stage_id' => $stage->id,
                    'stage_queue_id' => $queue->id,
                    'external_product_id' => $catalog->id_vhsys,
                ]);
                $products->push($product);

                $productionQueueId = DB::table('production_item_queues')->insertGetId([
                    'product_id' => $product->id,
                    'stage_queue_id' => $queue->id,
                    'current_stage_id' => $stage->id,
                    'position' => 1,
                    'status' => $status,
                    'started_at' => $status !== 'pending' ? now()->subDays(fake()->numberBetween(1, 30)) : null,
                    'finished_at' => $status === 'done' ? now()->subHours(fake()->numberBetween(1, 72)) : null,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                $catalogVariation = $productVariations->firstWhere('product_id', $catalog->id);
                $allocationId = DB::table('production_product_variations')->insertGetId([
                    'production_product_id' => $product->id,
                    'product_variation_id' => $catalogVariation->id,
                    'quantity' => $product->product_quantity,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                if ($status !== 'done') {
                    $supplyVariation = $supplyVariations[($orderIndex + $itemIndex) % $supplyVariations->count()];
                    DB::table('stock_reservations')->insert([
                        'production_product_id' => $product->id,
                        'production_product_variation_id' => $allocationId,
                        'catalog_product_id' => $catalog->id,
                        'product_variation_id' => $catalogVariation->id,
                        'supply_id' => $supplyVariation->supply_id,
                        'supply_variation_id' => $supplyVariation->id,
                        'quantity' => fake()->randomFloat(4, 0.1, 4),
                        'status' => 'active',
                        'reserved_by' => $operators[$orderIndex % $operators->count()]->id,
                        'reserved_at' => now()->subDays(fake()->numberBetween(1, 20)),
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }

                if ($status !== 'pending') {
                    DB::table('stages_logs')->insert([
                        'product_id' => $product->id,
                        'production_item_queue_id' => $productionQueueId,
                        'stage_id' => $stage->id,
                        'user_id' => $operators[$orderIndex % $operators->count()]->id,
                        'started_at' => now()->subHours(fake()->numberBetween(3, 120)),
                        'stopped_at' => $status === 'done' ? now()->subHours(fake()->numberBetween(1, 2)) : null,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            }
        }

        return [$orders, $products];
    }

    private function seedStock(Collection $users, Collection $stages, Collection $collaborators, Collection $supplies, Collection $supplyVariations, Collection $catalogProducts, Collection $productVariations, Collection $productionProducts): void
    {
        $admin = $users->firstWhere('role', 'admin');
        $setting = StockSetting::current();
        $capabilitySets = [
            ['view'],
            ['edit'],
            ['stage_list'],
            ['edit', 'stage_list'],
            [],
        ];
        $setting->responsibleStages()->sync($stages->mapWithKeys(function ($stage, $index) use ($capabilitySets) {
            $capabilities = collect($capabilitySets[$index % count($capabilitySets)]);
            if ($capabilities->isEmpty()) {
                return [];
            }

            $legacyPermission = $capabilities->contains('edit')
                ? 'edit'
                : ($capabilities->contains('stage_list') ? 'stage_list' : 'view');

            return [$stage->id => [
                'permission' => $legacyPermission,
                'can_view' => $capabilities->contains('view'),
                'can_edit' => $capabilities->contains('edit'),
                'can_stage_list' => $capabilities->contains('stage_list'),
            ]];
        })->all());
        $setting->update(['responsible_stage_id' => $stages[1]?->id]);

        foreach ($stages->take(6) as $stageIndex => $stage) {
            foreach (range(1, 2) as $blockIndex) {
                $list = StockStageList::query()->create([
                    'stage_id' => $stage->id,
                    'name' => "Bloco Demo {$blockIndex}",
                    'position' => $blockIndex,
                    'active' => true,
                    'created_by' => $admin->id,
                    'updated_by' => $admin->id,
                ]);
                foreach ($supplyVariations->slice(($stageIndex * 10) + (($blockIndex - 1) * 5), 5) as $position => $variation) {
                    $list->items()->create(['supply_id' => $variation->supply_id, 'supply_variation_id' => $variation->id, 'position' => $position + 1]);
                }
            }
        }

        $movementRows = [];
        foreach (range(1, self::STOCK_MOVEMENTS) as $index) {
            $variation = $supplyVariations[($index - 1) % $supplyVariations->count()];
            $previous = fake()->randomFloat(4, 0, 500);
            $type = fake()->randomElement(['entry', 'exit', 'adjustment', 'correction']);
            $quantity = fake()->randomFloat(4, 0.1, 40);
            $new = in_array($type, ['adjustment', 'correction'], true) ? $quantity : max(0, $previous + ($type === 'entry' ? $quantity : -$quantity));
            $movementRows[] = [
                'item_type' => 'supply', 'item_id' => $variation->supply_id, 'supply_variation_id' => $variation->id,
                'movement_type' => $type, 'quantity' => $quantity, 'previous_stock' => $previous, 'new_stock' => $new,
                'note' => 'Movimentação gerada para demonstração.', 'user_id' => $users[$index % $users->count()]->id,
                'collaborator_id' => $collaborators[$index % $collaborators->count()]->id,
                'collaborator_name' => $collaborators[$index % $collaborators->count()]->name,
                'created_at' => now()->subHours($index % 720), 'updated_at' => now()->subHours($index % 720),
            ];
        }
        DB::table('stock_movements')->insert($movementRows);

        $entryMovements = DB::table('stock_movements')->where('movement_type', 'entry')->limit(80)->get();
        foreach ($entryMovements as $index => $movement) {
            DB::table('supply_entries')->insert([
                'supply_id' => $movement->item_id,
                'stock_movement_id' => $movement->id,
                'supplier_name' => 'Fornecedor Demo '.(($index % 12) + 1),
                'invoice_number' => 'NF-DEMO-'.str_pad((string) ($index + 1), 6, '0', STR_PAD_LEFT),
                'received_at' => now()->subDays($index % 90)->toDateString(),
                'unit_cost' => fake()->randomFloat(4, 1, 300),
                'total_cost' => fake()->randomFloat(2, 50, 5000),
                'batch_number' => 'LOTE-'.($index + 1),
                'notes' => 'Entrada demonstrativa.',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        foreach ($supplies->take(60) as $index => $output) {
            $component = $supplies[($index + 61) % $supplies->count()];
            $outputVariation = $supplyVariations->firstWhere('supply_id', $output->id);
            $componentVariation = $supplyVariations->firstWhere('supply_id', $component->id);
            DB::table('supply_compositions')->updateOrInsert(
                ['output_supply_variation_id' => $outputVariation->id, 'component_supply_variation_id' => $componentVariation->id],
                [
                    'output_supply_id' => $output->id, 'component_supply_id' => $component->id,
                    'quantity_per_unit' => fake()->randomFloat(4, 0.1, 5), 'pieces' => null,
                    'created_at' => now(), 'updated_at' => now(),
                ],
            );
        }

        foreach ($supplies->take(50) as $index => $supply) {
            DB::table('supply_production_batches')->insert([
                'output_supply_id' => $supply->id,
                'output_supply_variation_id' => $supplyVariations->firstWhere('supply_id', $supply->id)->id,
                'quantity_produced' => fake()->randomFloat(4, 1, 40),
                'components_snapshot' => json_encode([['name' => 'Componente Demo', 'quantity_consumed' => 1.5]]),
                'notes' => 'Lote demonstrativo.', 'user_id' => $admin->id,
                'produced_at' => now()->subDays($index % 60), 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        foreach ($users->take(30) as $userIndex => $user) {
            foreach (range(0, 3) as $offset) {
                $supply = $supplies[($userIndex * 4 + $offset) % $supplies->count()];
                DB::table('stock_favorites')->insert([
                    'user_id' => $user->id, 'item_type' => 'supply', 'item_id' => $supply->id,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }
    }

    private function seedOperationalHistory(Collection $users, Collection $stages, Collection $collaborators, Collection $orders, Collection $products): void
    {
        $admins = $users->where('role', 'admin')->values();
        $operators = $users->where('role', 'operator')->values();
        $finished = $products->where('product_status', 'done')->values();
        $active = $products->where('product_status', 'in_progress')->values();

        foreach ($finished->take(120) as $index => $product) {
            DB::table('label_print_events')->insert([
                'product_id' => $product->id, 'product_barcode' => (string) $product->product_barcode,
                'printed_by_user_id' => $admins[$index % $admins->count()]->id,
                'event_type' => $index % 8 === 0 ? 'reimpressao' : 'impressao', 'origin' => 'seeder', 'printer_name' => 'Impressora Demo',
                'printed_at' => now()->subHours($index), 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $stageLogs = DB::table('stages_logs')->whereNotNull('stopped_at')->limit(40)->get();
        foreach ($stageLogs as $index => $stageLog) {
            $checklistItems = DB::table('stage_checklist_items')->where('stage_id', $stageLog->stage_id)->limit(4)->get();
            if ($checklistItems->isEmpty()) {
                continue;
            }
            $collaborator = $collaborators[$index % $collaborators->count()];
            $submissionId = DB::table('stage_checklist_submissions')->insertGetId([
                'stage_log_id' => $stageLog->id, 'product_id' => $stageLog->product_id, 'stage_id' => $stageLog->stage_id,
                'user_id' => $operators[$index % $operators->count()]->id, 'collaborator_id' => $collaborator->id,
                'collaborator_name' => $collaborator->name, 'observations' => 'Checklist demonstrativo concluído.',
                'completed_at' => $stageLog->stopped_at, 'created_at' => now(), 'updated_at' => now(),
            ]);
            foreach ($checklistItems as $item) {
                DB::table('stage_checklist_responses')->insert([
                    'submission_id' => $submissionId, 'checklist_item_id' => $item->id,
                    'description_snapshot' => $item->description, 'answer' => true,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }

        foreach ($active->take(30) as $index => $product) {
            DB::table('product_stage_returns')->insert([
                'product_id' => $product->id,
                'from_stage_id' => $stages[($index + 1) % $stages->count()]->id,
                'to_stage_id' => $stages[$index % $stages->count()]->id,
                'user_id' => $operators[$index % $operators->count()]->id,
                'reason' => 'Ajuste de qualidade demonstrativo.', 'returned_at' => now()->subDays($index % 20),
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        foreach ($operators->take(20) as $index => $operator) {
            $generalPauseId = DB::table('operator_general_pauses')->insertGetId([
                'user_id' => $operator->id, 'pause_type' => 'meal', 'reason' => 'Intervalo demonstrativo',
                'started_at' => now()->subDays($index)->subHour(), 'ended_at' => now()->subDays($index),
                'created_at' => now(), 'updated_at' => now(),
            ]);

            $stageLog = DB::table('stages_logs')->where('user_id', $operator->id)->first();
            if ($stageLog) {
                DB::table('stage_log_pauses')->insert([
                    'stage_log_id' => $stageLog->id,
                    'user_id' => $operator->id,
                    'operator_general_pause_id' => $generalPauseId,
                    'pause_scope' => 'general',
                    'pause_type' => 'meal',
                    'reason' => 'Intervalo demonstrativo',
                    'paused_at' => now()->subDays($index)->subHour(),
                    'resumed_at' => now()->subDays($index),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }

        foreach ($orders->where('order_status', 'in_progress')->take(70) as $index => $order) {
            $acknowledged = $index % 3 === 0;
            $alertId = DB::table('production_order_alerts')->insertGetId([
                'order_id' => $order->order_id, 'detected_at' => now()->subHours($index + 1),
                'acknowledged_at' => $acknowledged ? now()->subHours($index) : null,
                'acknowledged_by' => $acknowledged ? $operators[$index % $operators->count()]->id : null,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            if ($acknowledged) {
                DB::table('production_alert_receipts')->insert([
                    'alert_type' => 'order', 'alert_id' => $alertId,
                    'user_id' => $operators[$index % $operators->count()]->id, 'acknowledged_at' => now(),
                ]);
            }
        }

        foreach ($products->take(90) as $index => $product) {
            $acknowledged = $index % 4 === 0;
            $alertId = DB::table('production_change_alerts')->insertGetId([
                'order_id' => $product->order_id, 'product_id' => $product->id,
                'subject' => $product->product_description, 'changes' => json_encode(['product_notes' => ['old' => null, 'new' => 'Alteração demo']]),
                'changed_by' => $admins[$index % $admins->count()]->id,
                'acknowledged_at' => $acknowledged ? now() : null,
                'acknowledged_by' => $acknowledged ? $operators[$index % $operators->count()]->id : null,
                'created_at' => now()->subHours($index), 'updated_at' => now()->subHours($index),
            ]);
            if ($acknowledged) {
                DB::table('production_alert_receipts')->insert([
                    'alert_type' => 'change', 'alert_id' => $alertId,
                    'user_id' => $operators[$index % $operators->count()]->id, 'acknowledged_at' => now(),
                ]);
            }
        }

        foreach (range(1, 140) as $index) {
            DB::table('operator_admin_notifications')->insert([
                'sender_id' => $operators[$index % $operators->count()]->id,
                'recipient_id' => $admins[$index % $admins->count()]->id,
                'message' => "Notificação demonstrativa {$index}",
                'viewed_at' => $index % 2 === 0 ? now() : null,
                'acknowledged_at' => $index % 4 === 0 ? now() : null,
                'created_at' => now()->subMinutes($index), 'updated_at' => now()->subMinutes($index),
            ]);
        }

        foreach (range(1, 400) as $index) {
            $user = $users[$index % $users->count()];
            DB::table('logs')->insert([
                'created_at' => now()->subMinutes($index), 'type' => fake()->randomElement(['create', 'update', 'validate']),
                'user' => $user->name, 'user_id' => $user->id,
                'collaborator_id' => $collaborators[$index % $collaborators->count()]->id,
                'collaborator_name' => $collaborators[$index % $collaborators->count()]->name,
                'message' => "Registro demonstrativo {$index}",
            ]);
        }

        foreach (range(1, 80) as $index) {
            DB::table('vhsys_order_sync_candidates')->insert([
                'external_order_id' => 'SYNC-DEMO-'.$index, 'order_sequence' => 900000 + $index,
                'external_status' => 'Em andamento', 'snapshot' => json_encode(['demo' => true]),
                'last_checked_at' => now()->subMinutes($index), 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        DB::table('vhsys_order_sync_states')->insert(['full_scan_completed_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('factory_panel_settings')->updateOrInsert(['id' => 1], ['announcement' => 'Ambiente demonstrativo populado por factories.', 'updated_at' => now(), 'created_at' => now()]);
    }
}
