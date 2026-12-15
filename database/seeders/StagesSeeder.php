<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class StagesSeeder extends Seeder
{
    public function run(): void
    {
        foreach ([
            ['stage_key' => 'marcenaria', 'stage_name' => 'Marcenaria Miguel'],
            ['stage_key' => 'tapecaria', 'stage_name' => 'Tapeçaria'],
            ['stage_key' => 'costura', 'stage_name' => 'Costura'],
            ['stage_key' => 'embalagem', 'stage_name' => 'Embalagem'],
            ['stage_key' => 'espumaria', 'stage_name' => 'Espumaria'],
            ['stage_key' => 'mdf', 'stage_name' => 'MDF Geraldo'],
            ['stage_key' => 'router', 'stage_name' => 'Router CNC'],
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
