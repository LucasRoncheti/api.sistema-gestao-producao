<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class StagesSeeder extends Seeder
{
    public function run(): void
    {
        foreach ([
            ['stage_key' => 'new', 'stage_name' => 'Novo'],
            ['stage_key' => 'analysis', 'stage_name' => 'Analise'],
            ['stage_key' => 'production', 'stage_name' => 'Producao'],
            ['stage_key' => 'finishing', 'stage_name' => 'Finalizacao'],
            ['stage_key' => 'done', 'stage_name' => 'Concluido'],
        ] as $stage) {
            DB::table('stages')->updateOrInsert(
                ['stage_key' => $stage['stage_key']],
                [
                    'stage_name' => $stage['stage_name'],
                    'active' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]
            );
        }
    }
}
