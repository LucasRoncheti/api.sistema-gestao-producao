<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('supply_compositions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('output_supply_id')->constrained('supplies')->restrictOnDelete();
            $table->foreignId('component_supply_id')->constrained('supplies')->restrictOnDelete();
            $table->decimal('quantity_per_unit', 16, 4);
            $table->timestamps();

            $table->unique(['output_supply_id', 'component_supply_id']);
            $table->index('component_supply_id');
        });

        Schema::create('supply_production_batches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('output_supply_id')->constrained('supplies')->restrictOnDelete();
            $table->decimal('quantity_produced', 16, 4);
            $table->json('components_snapshot');
            $table->text('notes')->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('produced_at');
            $table->timestamps();

            $table->index(['output_supply_id', 'produced_at']);
        });

        Schema::table('stock_movements', function (Blueprint $table) {
            $table->foreignId('supply_production_batch_id')
                ->nullable()
                ->after('user_id')
                ->constrained('supply_production_batches')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('stock_movements', function (Blueprint $table) {
            $table->dropConstrainedForeignId('supply_production_batch_id');
        });

        Schema::dropIfExists('supply_production_batches');
        Schema::dropIfExists('supply_compositions');
    }
};
