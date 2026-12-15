<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;

class LogsTableSeeder extends Seeder
{
    public function run(): void
    {
        $adminId   = DB::table('users')->where('login', 'admin')->value('id');
        $operador1 = DB::table('users')->where('login', 'operador1')->value('id');
        $operador2 = DB::table('users')->where('login', 'operador2')->value('id');

        $base = Carbon::now()->subDays(10);

        DB::table('logs')->insert([
            // Logs relacionados ao voucher CP-0001
            [
                'type'       => 'voucher_created',
                'user'       => 'admin',
                'user_id'    => $adminId,
                'voucher_id' => 'CP-0001',
                'message'    => 'Voucher CP-0001 criado pelo administrador.',
                'created_at' => $base->copy(),
            ],

            // Logs para CP-0002
            [
                'type'       => 'voucher_created',
                'user'       => 'admin',
                'user_id'    => $adminId,
                'voucher_id' => 'CP-0002',
                'message'    => 'Voucher CP-0002 criado pelo administrador.',
                'created_at' => $base->copy()->subDays(2),
            ],
            [
                'type'       => 'voucher_validated',
                'user'       => 'operador1',
                'user_id'    => $operador1,
                'voucher_id' => 'CP-0002',
                'message'    => 'Voucher CP-0002 validado na recepção.',
                'created_at' => $base->copy()->subDays(1)->setTime(9, 15),
            ],
            [
                'type'       => 'voucher_activated',
                'user'       => 'operador1',
                'user_id'    => $operador1,
                'voucher_id' => 'CP-0002',
                'message'    => 'Voucher CP-0002 ativado para check-in.',
                'created_at' => $base->copy()->subDays(1)->setTime(10, 0),
            ],

            // Logs para CP-0003
            [
                'type'       => 'voucher_created',
                'user'       => 'admin',
                'user_id'    => $adminId,
                'voucher_id' => 'CP-0003',
                'message'    => 'Voucher CP-0003 criado para Day Use.',
                'created_at' => $base->copy()->subDays(5),
            ],
            [
                'type'       => 'voucher_validated',
                'user'       => 'operador2',
                'user_id'    => $operador2,
                'voucher_id' => 'CP-0003',
                'message'    => 'Voucher CP-0003 validado na portaria.',
                'created_at' => $base->copy()->subDays(4)->setTime(8, 30),
            ],
            [
                'type'       => 'voucher_activated',
                'user'       => 'operador2',
                'user_id'    => $operador2,
                'voucher_id' => 'CP-0003',
                'message'    => 'Voucher CP-0003 ativado para acesso ao parque.',
                'created_at' => $base->copy()->subDays(4)->setTime(9, 0),
            ],
            [
                'type'       => 'voucher_used',
                'user'       => 'operador2',
                'user_id'    => $operador2,
                'voucher_id' => 'CP-0003',
                'message'    => 'Voucher CP-0003 marcado como utilizado.',
                'created_at' => $base->copy()->subDays(4)->setTime(16, 0),
            ],

            // Logs para CP-0004 (cancelado)
            [
                'type'       => 'voucher_created',
                'user'       => 'admin',
                'user_id'    => $adminId,
                'voucher_id' => 'CP-0004',
                'message'    => 'Voucher CP-0004 criado com crédito de consumo.',
                'created_at' => $base->copy()->subDays(7),
            ],
            [
                'type'       => 'voucher_canceled',
                'user'       => 'admin',
                'user_id'    => $adminId,
                'voucher_id' => 'CP-0004',
                'message'    => 'Voucher CP-0004 cancelado a pedido do cliente.',
                'created_at' => $base->copy()->subDays(6)->setTime(11, 0),
            ],
        ]);
    }
}
