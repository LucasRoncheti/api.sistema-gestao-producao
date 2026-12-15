<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('supply_variations')) {
            Schema::create('supply_variations', function (Blueprint $table) {
                $table->id();
                $table->foreignId('supply_id')->constrained('supplies')->cascadeOnDelete();
                $table->string('name');
                $table->string('sku')->nullable()->index();
                $table->string('unit_measure', 30);
                $table->json('attributes')->nullable();
                $table->decimal('current_stock', 15, 4)->default(0);
                $table->decimal('minimum_stock', 15, 4)->default(0);
                $table->string('status', 20)->default('active')->index();
                $table->text('thumbnail_path')->nullable();
                $table->text('notes')->nullable();
                $table->boolean('is_default')->default(false);
                $table->timestamps();
                $table->unique(['supply_id', 'name']);
                $table->index(['supply_id', 'status']);
            });
        }

        if (! Schema::hasTable('product_variations')) {
            Schema::create('product_variations', function (Blueprint $table) {
                $table->id();
                $table->foreignId('product_id')->constrained('produtos_vhsys')->cascadeOnDelete();
                $table->string('name');
                $table->string('sku')->nullable()->index();
                $table->json('attributes')->nullable();
                $table->decimal('current_stock', 15, 4)->default(0);
                $table->string('status', 20)->default('active')->index();
                $table->text('thumbnail_path')->nullable();
                $table->text('notes')->nullable();
                $table->boolean('is_default')->default(false);
                $table->timestamps();
                $table->unique(['product_id', 'name']);
                $table->index(['product_id', 'status']);
            });
        }

        if (! Schema::hasColumn('product_supply_compositions', 'product_variation_id')) {
            Schema::table('product_supply_compositions', function (Blueprint $table) {
                $table->dropUnique(['product_id', 'supply_id']);
                $table->foreignId('product_variation_id')->nullable()->after('product_id')->constrained('product_variations')->cascadeOnDelete();
                $table->foreignId('supply_variation_id')->nullable()->after('supply_id')->constrained('supply_variations')->restrictOnDelete();
                $table->index(['product_variation_id', 'supply_variation_id'], 'product_composition_variations_idx');
            });
        }

        if (! Schema::hasColumn('supply_compositions', 'output_supply_variation_id')) {
            Schema::table('supply_compositions', function (Blueprint $table) {
                $table->foreignId('output_supply_variation_id')->nullable()->after('output_supply_id')->constrained('supply_variations')->cascadeOnDelete();
                $table->foreignId('component_supply_variation_id')->nullable()->after('component_supply_id')->constrained('supply_variations')->restrictOnDelete();
            });
        }

        if (! Schema::hasTable('production_product_variations')) {
            Schema::create('production_product_variations', function (Blueprint $table) {
                $table->id();
                $table->foreignId('production_product_id')->constrained('products')->cascadeOnDelete();
                $table->foreignId('product_variation_id')->constrained('product_variations')->restrictOnDelete();
                $table->decimal('quantity', 16, 4);
                $table->timestamps();
                $table->unique(['production_product_id', 'product_variation_id'], 'production_product_variation_unique');
            });
        }

        if (! Schema::hasColumn('stock_reservations', 'supply_variation_id')) {
            // No MySQL, a UNIQUE composta pode ser escolhida como apoio da FK.
            // Cria um índice próprio antes de remover a restrição antiga.
            if (! $this->indexExists('stock_reservations', 'stock_reservations_production_product_fk_idx')) {
                Schema::table('stock_reservations', fn (Blueprint $table) => $table->index('production_product_id', 'stock_reservations_production_product_fk_idx'));
            }
            Schema::table('stock_reservations', function (Blueprint $table) {
                $table->dropUnique(['production_product_id', 'supply_id']);
                $table->foreignId('supply_variation_id')->nullable()->after('supply_id')->constrained('supply_variations')->restrictOnDelete();
                $table->foreignId('product_variation_id')->nullable()->after('catalog_product_id')->constrained('product_variations')->nullOnDelete();
                $table->foreignId('production_product_variation_id')->nullable()->after('production_product_id')->constrained('production_product_variations')->nullOnDelete();
                $table->index(['supply_variation_id', 'status']);
                $table->unique(['production_product_variation_id', 'supply_variation_id'], 'reservation_allocation_variation_unique');
            });
        }

        if (! Schema::hasColumn('stock_movements', 'supply_variation_id')) {
            Schema::table('stock_movements', function (Blueprint $table) {
                $table->foreignId('supply_variation_id')->nullable()->after('item_id')->constrained('supply_variations')->nullOnDelete();
                $table->foreignId('product_variation_id')->nullable()->after('supply_variation_id')->constrained('product_variations')->nullOnDelete();
                $table->foreignId('production_product_id')->nullable()->after('product_variation_id')->constrained('products')->nullOnDelete();
            });
        }

        $now = now();
        foreach (DB::table('supplies')->orderBy('id')->get() as $supply) {
            if (DB::table('supply_variations')->where('supply_id', $supply->id)->where('is_default', true)->exists()) {
                continue;
            }
            DB::table('supply_variations')->insert([
                'supply_id' => $supply->id, 'name' => 'Padrão', 'unit_measure' => $supply->unit_measure,
                'current_stock' => $supply->current_stock, 'minimum_stock' => $supply->minimum_stock,
                'status' => $supply->status, 'thumbnail_path' => $supply->thumbnail_path,
                'is_default' => true, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
        foreach (DB::table('produtos_vhsys')->orderBy('id')->get() as $product) {
            if (DB::table('product_variations')->where('product_id', $product->id)->where('is_default', true)->exists()) {
                continue;
            }
            DB::table('product_variations')->insert([
                'product_id' => $product->id, 'name' => 'Padrão', 'sku' => $product->codigo,
                'current_stock' => $product->estoque_informado ?? 0, 'status' => $product->ativo ? 'active' : 'inactive',
                'is_default' => true, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
        foreach (DB::table('products')->whereNotNull('external_product_id')->orderBy('id')->get() as $productionProduct) {
            $catalogId = DB::table('produtos_vhsys')->where('id_vhsys', $productionProduct->external_product_id)->value('id');
            $variationId = $catalogId ? DB::table('product_variations')->where('product_id', $catalogId)->where('is_default', true)->value('id') : null;
            if ($variationId && ! DB::table('production_product_variations')->where('production_product_id', $productionProduct->id)->where('product_variation_id', $variationId)->exists()) {
                DB::table('production_product_variations')->insert([
                    'production_product_id' => $productionProduct->id, 'product_variation_id' => $variationId,
                    'quantity' => $productionProduct->product_quantity ?? 0, 'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }

        DB::table('product_supply_compositions')->orderBy('id')->get()->each(function ($composition) {
            DB::table('product_supply_compositions')->where('id', $composition->id)->update([
                'product_variation_id' => DB::table('product_variations')->where('product_id', $composition->product_id)->where('is_default', true)->value('id'),
                'supply_variation_id' => DB::table('supply_variations')->where('supply_id', $composition->supply_id)->where('is_default', true)->value('id'),
            ]);
        });
        DB::table('supply_compositions')->orderBy('id')->get()->each(function ($composition) {
            DB::table('supply_compositions')->where('id', $composition->id)->update([
                'output_supply_variation_id' => DB::table('supply_variations')->where('supply_id', $composition->output_supply_id)->where('is_default', true)->value('id'),
                'component_supply_variation_id' => DB::table('supply_variations')->where('supply_id', $composition->component_supply_id)->where('is_default', true)->value('id'),
            ]);
        });
        DB::table('stock_reservations')->orderBy('id')->get()->each(function ($reservation) {
            $productVariationId = $reservation->catalog_product_id ? DB::table('product_variations')->where('product_id', $reservation->catalog_product_id)->where('is_default', true)->value('id') : null;
            DB::table('stock_reservations')->where('id', $reservation->id)->update([
                'supply_variation_id' => DB::table('supply_variations')->where('supply_id', $reservation->supply_id)->where('is_default', true)->value('id'),
                'product_variation_id' => $productVariationId,
                'production_product_variation_id' => $productVariationId ? DB::table('production_product_variations')->where('production_product_id', $reservation->production_product_id)->where('product_variation_id', $productVariationId)->value('id') : null,
            ]);
        });
        DB::table('stock_movements')->where('item_type', 'supply')->orderBy('id')->get()->each(function ($movement) {
            DB::table('stock_movements')->where('id', $movement->id)->update([
                'supply_variation_id' => DB::table('supply_variations')->where('supply_id', $movement->item_id)->where('is_default', true)->value('id'),
            ]);
        });

        if (! $this->indexExists('product_supply_compositions', 'product_variation_supply_variation_unique')) {
            Schema::table('product_supply_compositions', function (Blueprint $table) {
                $table->unique(['product_variation_id', 'supply_variation_id'], 'product_variation_supply_variation_unique');
            });
        }
    }

    public function down(): void
    {
        Schema::table('stock_movements', fn (Blueprint $table) => $table->dropConstrainedForeignId('production_product_id'));
        Schema::table('stock_movements', fn (Blueprint $table) => $table->dropConstrainedForeignId('product_variation_id'));
        Schema::table('stock_movements', fn (Blueprint $table) => $table->dropConstrainedForeignId('supply_variation_id'));
        Schema::table('stock_reservations', function (Blueprint $table) {
            $table->dropUnique('reservation_allocation_variation_unique');
            $table->dropConstrainedForeignId('production_product_variation_id');
        });
        Schema::table('stock_reservations', fn (Blueprint $table) => $table->dropConstrainedForeignId('product_variation_id'));
        Schema::table('stock_reservations', fn (Blueprint $table) => $table->dropConstrainedForeignId('supply_variation_id'));
        Schema::table('stock_reservations', function (Blueprint $table) {
            $table->unique(['production_product_id', 'supply_id']);
            $table->dropIndex('stock_reservations_production_product_fk_idx');
        });
        Schema::dropIfExists('production_product_variations');
        Schema::table('supply_compositions', fn (Blueprint $table) => $table->dropConstrainedForeignId('component_supply_variation_id'));
        Schema::table('supply_compositions', fn (Blueprint $table) => $table->dropConstrainedForeignId('output_supply_variation_id'));
        Schema::table('product_supply_compositions', function (Blueprint $table) {
            $table->dropUnique('product_variation_supply_variation_unique');
            $table->dropIndex('product_composition_variations_idx');
            $table->dropConstrainedForeignId('supply_variation_id');
            $table->dropConstrainedForeignId('product_variation_id');
            $table->unique(['product_id', 'supply_id']);
        });
        Schema::dropIfExists('product_variations');
        Schema::dropIfExists('supply_variations');
    }

    private function indexExists(string $table, string $index): bool
    {
        if (DB::getDriverName() === 'sqlite') {
            return collect(DB::select("PRAGMA index_list('{$table}')"))->contains(fn ($item) => $item->name === $index);
        }

        return count(DB::select("SHOW INDEX FROM `{$table}` WHERE Key_name = ?", [$index])) > 0;
    }
};
