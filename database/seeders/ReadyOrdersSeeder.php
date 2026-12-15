<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ReadyOrdersSeeder extends Seeder
{
    public function run(): void
    {
        $now = now();

        $doneStageId = DB::table('stages')->where('stage_key', 'done')->value('id');
        if (! $doneStageId) {
            $doneStageId = DB::table('stages')->insertGetId([
                'stage_key' => 'done',
                'stage_name' => 'Concluido',
                'active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $queueId = DB::table('stage_queues')->where('queue_name', 'Fila Padrao')->value('id');
        if (! $queueId) {
            $queueId = DB::table('stage_queues')->insertGetId([
                'queue_name' => 'Fila Padrao',
                'queue_notes' => 'Fluxo principal',
                'active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $orders = [
            [
                'order_id' => 'READY-9001',
                'order_sequence' => 9001,
                'client_id' => 9001,
                'client_name' => 'Salao Bella Forma',
                'order_notes' => 'Pedido pronto para testar emissao de nota.',
                'vhsys_order_notes' => 'Entregar pela manha. Conferir volumes antes da saida.',
                'order_date' => $now->copy()->subDays(5),
                'order_status' => 'done',
                'invoice_issued' => false,
                'invoice_issued_at' => null,
                'products' => [
                    ['description' => 'Cadeira Hidraulica Reclinavel', 'quantity' => '2.0000'],
                    ['description' => 'Lavatorio Cuba Porcelana', 'quantity' => '1.0000'],
                ],
            ],
            [
                'order_id' => 'READY-9002',
                'order_sequence' => 9002,
                'client_id' => 9002,
                'client_name' => 'Studio Fio & Arte',
                'order_notes' => 'Cliente pediu conferencia extra das etiquetas.',
                'vhsys_order_notes' => 'Separar nota junto com romaneio.',
                'order_date' => $now->copy()->subDays(4),
                'order_status' => 'done',
                'invoice_issued' => false,
                'invoice_issued_at' => null,
                'products' => [
                    ['description' => 'Bancada Manicure Dupla', 'quantity' => '1.0000'],
                    ['description' => 'Carrinho Auxiliar Organizador', 'quantity' => '3.0000'],
                    ['description' => 'Mocho Profissional', 'quantity' => '2.0000'],
                ],
            ],
            [
                'order_id' => 'READY-9003',
                'order_sequence' => 9003,
                'client_id' => 9003,
                'client_name' => 'Espaco Navalha Premium',
                'order_notes' => 'Pedido ja faturado para validar filtro visual.',
                'vhsys_order_notes' => 'Nota emitida pelo teste do backend.',
                'order_date' => $now->copy()->subDays(3),
                'order_status' => 'done',
                'invoice_issued' => true,
                'invoice_issued_at' => $now->copy()->subHours(6),
                'products' => [
                    ['description' => 'Poltrona Barbeiro Vintage', 'quantity' => '1.0000'],
                    ['description' => 'Espelho Camarim LED', 'quantity' => '2.0000'],
                ],
            ],
        ];

        DB::transaction(function () use ($orders, $doneStageId, $queueId, $now) {
            foreach ($orders as $order) {
                $orderPayload = [
                    'order_sequence' => (string) $order['order_sequence'],
                    'client_id' => $order['client_id'],
                    'client_name' => $order['client_name'],
                    'order_notes' => $order['order_notes'],
                    'order_date' => $order['order_date'],
                    'order_status' => $order['order_status'],
                    'created_at' => $now,
                    'updated_at' => $now,
                ];

                if (Schema::hasColumn('orders', 'vhsys_order_notes')) {
                    $orderPayload['vhsys_order_notes'] = $order['vhsys_order_notes'];
                }

                if (Schema::hasColumn('orders', 'invoice_issued')) {
                    $orderPayload['invoice_issued'] = $order['invoice_issued'];
                }

                if (Schema::hasColumn('orders', 'invoice_issued_at')) {
                    $orderPayload['invoice_issued_at'] = $order['invoice_issued_at'];
                }

                DB::table('orders')->updateOrInsert(
                    ['order_id' => $order['order_id']],
                    $orderPayload
                );

                DB::table('products')->where('order_id', $order['order_id'])->delete();

                foreach ($order['products'] as $index => $product) {
                    $externalItemId = ($order['order_sequence'] * 100) + $index + 1;

                    $productPayload = [
                        'order_id' => $order['order_id'],
                        'product_description' => $product['description'],
                        'product_notes' => 'Produto finalizado pelo seeder de pedidos prontos.',
                        'product_status' => 'done',
                        'current_stage_id' => $doneStageId,
                        'stage_queue_id' => $queueId,
                        'product_barcode' => 8800000000 + $externalItemId,
                        'external_item_id' => $externalItemId,
                        'external_product_id' => 990000 + $externalItemId,
                        'created_at' => $now->copy()->subDays(2),
                        'updated_at' => $now->copy()->subMinutes(($index + 1) * 15),
                    ];

                    if (Schema::hasColumn('products', 'product_quantity')) {
                        $productPayload['product_quantity'] = $product['quantity'];
                    }

                    if (Schema::hasColumn('products', 'product_image_url')) {
                        $productPayload['product_image_url'] = 'https://placehold.co/640x480?text='.urlencode($product['description']);
                    }

                    DB::table('products')->insert($productPayload);
                }
            }
        });
    }
}
