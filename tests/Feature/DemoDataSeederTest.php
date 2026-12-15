<?php

namespace Tests\Feature;

use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class DemoDataSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_populates_a_consistent_demo_database(): void
    {
        $this->seed(DatabaseSeeder::class);

        $this->assertSame(10, DB::table('users')->count());
        $this->assertSame(8, DB::table('collaborators')->count());
        $this->assertSame(20, DB::table('supplies')->count());
        $this->assertSame(12, DB::table('produtos_vhsys')->count());
        $this->assertSame(12, DB::table('orders')->count());
        $this->assertSame(3, DB::table('orders')->whereNotNull('expected_delivery_date')->count());
        $this->assertDatabaseHas('production_deadline_settings', ['id' => 1, 'warning_starts_day' => -1, 'late_starts_day' => 0]);
        $this->assertGreaterThanOrEqual(24, DB::table('products')->count());
        $this->assertSame(30, DB::table('stock_movements')->count());
        $this->assertSame(12, DB::table('stock_stage_lists')->count());
        $this->assertSame(0, DB::table('stages_logs')->count());
        $this->assertSame(0, DB::table('stage_log_pauses')->count());
        $this->assertSame(0, DB::table('orders')->where('order_status', '!=', 'pending')->count());
        $this->assertSame(0, DB::table('products')->where('product_status', '!=', 'pending')->count());
        $this->assertSame(0, DB::table('production_item_queues')->where('status', '!=', 'pending')->count());
        $this->assertTrue(Hash::check('password', DB::table('users')->where('login', 'admin@linea.local')->value('password')));
        $this->assertTrue(Hash::check('2001', DB::table('users')->where('login', 'marcenaria@linea.local')->value('pin_hash')));
        $this->assertSame(1, DB::table('queue_parallel_stages')->where('active', true)->count());

        $mismatchedSubcategories = DB::table('supplies')
            ->join('supply_subcategories', 'supply_subcategories.id', '=', 'supplies.subcategory_id')
            ->whereColumn('supplies.category_id', '!=', 'supply_subcategories.category_id')
            ->count();

        $this->assertSame(0, $mismatchedSubcategories);
        $this->assertSame(0, DB::table('personal_access_tokens')->count());
        $this->assertSame(0, DB::table('collaborator_sessions')->count());
        foreach (['product_variations', 'supply_variations'] as $table) {
            $attributes = DB::table($table)->whereNotNull('attributes')->pluck('attributes');
            $this->assertNotEmpty($attributes);
            foreach ($attributes as $json) {
                $list = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
                $this->assertTrue(array_is_list($list));
                foreach ($list as $attribute) {
                    $this->assertIsString($attribute['name']);
                    $this->assertIsString($attribute['value']);
                }
            }
        }
    }
}
