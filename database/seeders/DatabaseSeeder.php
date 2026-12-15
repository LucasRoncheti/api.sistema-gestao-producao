<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call([
            // UsersTableSeeder::class,
            StageQueuesSeeder::class,
            StagesSeeder::class,
            StageQueueStagesSeeder::class,
            StageChecklistItemsSeeder::class,
            // ReadyOrdersSeeder::class,
        ]);
    }
}
