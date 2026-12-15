<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // No MySQL, o índice único antigo pode ter sido escolhido como apoio da FK.
        Schema::table('supply_compositions', function (Blueprint $table) {
            $table->index('output_supply_id', 'supply_compositions_output_supply_fk_idx');
        });

        Schema::table('supply_compositions', function (Blueprint $table) {
            $table->dropUnique(['output_supply_id', 'component_supply_id']);
            $table->unique(
                ['output_supply_variation_id', 'component_supply_id'],
                'supply_composition_output_variation_component_unique'
            );
        });

        Schema::table('supply_production_batches', function (Blueprint $table) {
            $table->foreignId('output_supply_variation_id')
                ->nullable()
                ->after('output_supply_id')
                ->constrained('supply_variations')
                ->nullOnDelete();
        });

        DB::table('supply_production_batches')->orderBy('id')->get()->each(function ($batch) {
            DB::table('supply_production_batches')->where('id', $batch->id)->update([
                'output_supply_variation_id' => DB::table('supply_variations')
                    ->where('supply_id', $batch->output_supply_id)
                    ->where('is_default', true)
                    ->value('id'),
            ]);
        });
    }

    public function down(): void
    {
        Schema::table('supply_production_batches', function (Blueprint $table) {
            $table->dropConstrainedForeignId('output_supply_variation_id');
        });

        Schema::table('supply_compositions', function (Blueprint $table) {
            $table->dropUnique('supply_composition_output_variation_component_unique');
        });

        $hasVariationSpecificDuplicates = DB::table('supply_compositions')
            ->select(['output_supply_id', 'component_supply_id'])
            ->groupBy(['output_supply_id', 'component_supply_id'])
            ->havingRaw('COUNT(*) > 1')
            ->exists();

        if (! $hasVariationSpecificDuplicates) {
            Schema::table('supply_compositions', function (Blueprint $table) {
                $table->unique(['output_supply_id', 'component_supply_id']);
            });
            Schema::table('supply_compositions', function (Blueprint $table) {
                $table->dropIndex('supply_compositions_output_supply_fk_idx');
            });
        }
    }
};
