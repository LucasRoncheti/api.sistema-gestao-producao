<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class StageQueueStagesSeeder extends Seeder
{
    public function run(): void
    {
        $stageIds = DB::table('stages')->pluck('id', 'stage_key');
        $queueIds = DB::table('stage_queues')->pluck('id', 'queue_name');
        $now = now();

        foreach ([
            'Fila Padrão' => ['marcenaria', 'costura', 'espumaria', 'tapecaria', 'embalagem'],
            'Cadeira Nail Designer' => ['costura'],
            'MDF' => ['mdf', 'embalagem'],
            'Fila lavatorio' => ['mdf', 'marcenaria', 'espumaria', 'tapecaria', 'costura', 'embalagem'],
            'Router' => ['router'],
            'RECALL OU REFORMA' => ['costura', 'tapecaria', 'embalagem'],
        ] as $queueName => $stageKeys) {
            foreach ($stageKeys as $index => $stageKey) {
                DB::table('stage_queue_stages')->updateOrInsert(
                    ['stage_queue_id' => $queueIds[$queueName], 'stage_id' => $stageIds[$stageKey]],
                    ['stage_order' => $index + 1, 'active' => true, 'created_at' => $now, 'updated_at' => $now],
                );
            }
        }

        DB::table('queue_parallel_stages')->updateOrInsert(
            ['stage_queue_id' => $queueIds['Fila Padrão'], 'stage_id' => $stageIds['costura']],
            ['parallel_start_order' => 1, 'parallel_end_order' => 3, 'active' => true, 'created_at' => $now, 'updated_at' => $now],
        );
    }
}
