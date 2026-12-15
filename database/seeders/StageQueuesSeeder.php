<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class StageQueuesSeeder extends Seeder
{
    public function run(): void
    {
        DB::table('stage_queues')->updateOrInsert(
            ['queue_name' => 'Fila Padrao'],
            [
                'queue_notes' => 'Fluxo principal',
                'active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]
        );
    }
}
