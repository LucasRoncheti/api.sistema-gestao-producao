<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class StageQueueStagesSeeder extends Seeder
{
    public function run(): void
    {
        $queueId = DB::table('stage_queues')
            ->where('queue_name', 'Fila Padrao')
            ->value('id');

        $stages = DB::table('stages')->pluck('id', 'stage_key');

        foreach ([
            ['stage_key' => 'new', 'stage_order' => 1],
            ['stage_key' => 'analysis', 'stage_order' => 2],
            ['stage_key' => 'production', 'stage_order' => 3],
            ['stage_key' => 'finishing', 'stage_order' => 4],
            ['stage_key' => 'done', 'stage_order' => 5],
        ] as $row) {
            DB::table('stage_queue_stages')->updateOrInsert(
                [
                    'stage_queue_id' => $queueId,
                    'stage_id' => $stages[$row['stage_key']],
                    'active' => true,
                ],
                [
                    'stage_order' => $row['stage_order'],
                    'created_at' => now(),
                    'updated_at' => now(),
                ]
            );
        }
    }
}
