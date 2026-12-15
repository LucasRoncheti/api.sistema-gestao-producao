<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Database\Seeders\UsersTableSeeder;  

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call([
            // UsersTableSeeder::class,
            StageQueuesSeeder::class,
            StagesSeeder::class,
            StageQueueStagesSeeder::class,
            // ReadyOrdersSeeder::class,
        ]);
    }
}
