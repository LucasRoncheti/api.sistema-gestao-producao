<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class StageQueuesSeeder extends Seeder
{
    public function run(): void
    {
        foreach ([
            ['queue_name' => 'Fila Padrão', 'queue_notes' => 'Fila padrão para maioria dos móveis', 'active' => true],
            ['queue_name' => 'Cadeira Nail Designer', 'queue_notes' => 'Teste de fila', 'active' => false],
            ['queue_name' => 'Fila de prod Nail Designer', 'queue_notes' => 'Para produzir cadeiras de nail designer', 'active' => false],
            ['queue_name' => 'MDF', 'queue_notes' => 'Marcenaria A', 'active' => true],
            ['queue_name' => 'Fila lavatorio', 'queue_notes' => 'fila marcenaria a e b', 'active' => true],
            ['queue_name' => 'Router', 'queue_notes' => 'Insumos que serão produzidos usando a router', 'active' => true],
            ['queue_name' => 'RECALL OU REFORMA', 'queue_notes' => null, 'active' => true],
        ] as $queue) {
            DB::table('stage_queues')->updateOrInsert(
                ['queue_name' => $queue['queue_name']],
                [...$queue, 'created_at' => now(), 'updated_at' => now()],
            );
        }
    }
}
