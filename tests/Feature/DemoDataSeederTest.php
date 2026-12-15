<?php

namespace Tests\Feature;

use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DemoDataSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_populates_a_consistent_demo_database(): void
    {
        $this->seed(DatabaseSeeder::class);

        $this->assertGreaterThanOrEqual(43, DB::table('users')->count());
        $this->assertGreaterThanOrEqual(48, DB::table('collaborators')->count());
        $this->assertGreaterThanOrEqual(120, DB::table('supplies')->count());
        $this->assertGreaterThanOrEqual(100, DB::table('produtos_vhsys')->count());
        $this->assertGreaterThanOrEqual(150, DB::table('orders')->count());
        $this->assertGreaterThanOrEqual(500, DB::table('products')->count());
        $this->assertGreaterThanOrEqual(600, DB::table('stock_movements')->count());
        $this->assertGreaterThanOrEqual(12, DB::table('stock_stage_lists')->count());
        $this->assertGreaterThan(0, DB::table('stage_checklist_submissions')->count());
        $this->assertGreaterThan(0, DB::table('stage_log_pauses')->count());

        $mismatchedSubcategories = DB::table('supplies')
            ->join('supply_subcategories', 'supply_subcategories.id', '=', 'supplies.subcategory_id')
            ->whereColumn('supplies.category_id', '!=', 'supply_subcategories.category_id')
            ->count();

        $this->assertSame(0, $mismatchedSubcategories);
        $this->assertSame(0, DB::table('personal_access_tokens')->count());
        $this->assertSame(0, DB::table('collaborator_sessions')->count());
    }
}
