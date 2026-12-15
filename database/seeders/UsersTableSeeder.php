<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Carbon\Carbon;

class UsersTableSeeder extends Seeder
{
    public function run(): void
    {
        $now = Carbon::now();

        DB::table('users')->insert([
            [
                'name'       => 'Administrador',
                'login'      => 'admin@admin.com',
                'password'   => Hash::make('admin123'),
                'role'       => 'admin',
                'status'     => 1,
                'barcode'    => '1234567890',
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'name'       => 'Operador 1',
                'login'      => 'operator@operator.com',
                'password'   => Hash::make('operador123'),
                'role'       => 'operator',
                'status'     => 1,
                'barcode'    => '0987654321',
                'created_at' => $now,
                'updated_at' => $now,
            ],
           
        ]);
    }
}
