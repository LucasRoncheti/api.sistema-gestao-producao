<?php

namespace Tests\Feature;

use App\Services\Migrations\ExistingMigrationInspector;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

class ReconcileMigrationsCommandTest extends TestCase
{
    private string $migrationDirectory;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        $this->migrationDirectory = 'storage/framework/testing/reconcile-'.bin2hex(random_bytes(8));
        mkdir(base_path($this->migrationDirectory), 0777, true);
    }

    protected function tearDown(): void
    {
        foreach (glob(base_path($this->migrationDirectory).'/*.php') as $file) {
            unlink($file);
        }
        rmdir(base_path($this->migrationDirectory));
        parent::tearDown();
    }

    private function migration(string $name, string $body): void
    {
        file_put_contents(base_path($this->migrationDirectory.'/'.$name.'.php'), '<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;
return new class extends Migration {
    public function up(): void {
'.$body.'
    }
};');
    }

    private function command(array $options = [])
    {
        return $this->artisan('migrate:reconcile', array_merge(['--path' => [$this->migrationDirectory]], $options));
    }

    public function test_recovers_existing_tables_runs_new_migrations_and_is_repeatable(): void
    {
        Schema::create('legacy_users', function (Blueprint $table) {
            $table->id();
            $table->string('login')->unique();
        });
        $this->migration('2024_01_01_000000_legacy_users', "Schema::create('legacy_users', function (Blueprint \$table) { \$table->id(); \$table->string('login')->unique(); });");
        $this->migration('2024_01_01_000001_new_table', "Schema::create('new_table', function (Blueprint \$table) { \$table->id(); });");
        $this->migration('2024_01_01_000002_alter_table', "Schema::table('new_table', function (Blueprint \$table) { \$table->string('description')->nullable(); });");
        $this->command()->assertSuccessful();

        $this->assertSame(0, DB::table('migrations')->where('migration', '2024_01_01_000000_legacy_users')->value('batch'));
        $this->assertTrue(Schema::hasColumn('new_table', 'description'));
        $this->assertSame(3, DB::table('migrations')->count());
        $this->command()->assertSuccessful();
        $this->assertSame(3, DB::table('migrations')->count());
    }

    public function test_dry_run_does_not_create_history_or_new_tables(): void
    {
        Schema::create('legacy', fn (Blueprint $table) => $table->id());
        $this->migration('2024_01_01_000000_legacy', "Schema::create('legacy', function (Blueprint \$table) { \$table->id(); });");
        $this->migration('2024_01_01_000001_new', "Schema::create('new_table', function (Blueprint \$table) { \$table->id(); });");
        $this->command(['--dry-run' => true])
            ->expectsOutput('Registraria no lote 0: 2024_01_01_000000_legacy')
            ->expectsOutput('Executaria: 2024_01_01_000001_new')
            ->assertSuccessful();
        $this->assertFalse(Schema::hasTable('migrations'));
        $this->assertFalse(Schema::hasTable('new_table'));
    }

    public function test_missing_column_blocks_registration_and_later_migrations(): void
    {
        Schema::create('legacy', fn (Blueprint $table) => $table->id());
        $this->migration('2024_01_01_000000_legacy', "Schema::create('legacy', function (Blueprint \$table) { \$table->id(); \$table->string('login'); });");
        $this->migration('2024_01_01_000001_new', "Schema::create('new_table', function (Blueprint \$table) { \$table->id(); });");
        $this->command()->assertFailed();
        $this->assertFalse(Schema::hasTable('migrations'));
        $this->assertFalse(Schema::hasTable('new_table'));
    }

    public function test_missing_unique_index_blocks_registration(): void
    {
        Schema::create('legacy', function (Blueprint $table) {
            $table->id();
            $table->string('login')->index();
        });
        $this->migration('2024_01_01_000000_legacy', "Schema::create('legacy', function (Blueprint \$table) { \$table->id(); \$table->string('login')->unique(); });");
        $this->command()->assertFailed();
        $this->assertFalse(Schema::hasTable('migrations'));
    }

    public function test_partially_created_multi_table_migration_is_not_registered(): void
    {
        Schema::create('legacy', fn (Blueprint $table) => $table->id());
        $this->migration('2024_01_01_000000_partial', "Schema::create('legacy', function (Blueprint \$table) { \$table->id(); }); Schema::create('missing', function (Blueprint \$table) { \$table->id(); });");
        $this->command()->assertFailed();
        $this->assertFalse(Schema::hasTable('migrations'));
        $this->assertFalse(Schema::hasTable('missing'));
    }

    public function test_data_migration_is_never_skipped_or_executed_during_preview(): void
    {
        Schema::create('legacy', fn (Blueprint $table) => $table->id());
        $this->migration('2024_01_01_000000_data', "DB::table('legacy')->insert(['id' => 1]);");
        $this->command(['--dry-run' => true])->assertSuccessful();
        $this->assertSame(0, DB::table('legacy')->count());
        $this->command()->assertSuccessful();
        $this->assertSame(1, DB::table('legacy')->count());
        $this->assertGreaterThan(0, DB::table('migrations')->value('batch'));
    }

    public function test_failure_in_ordinary_migration_is_not_recorded_as_success(): void
    {
        $this->migration('2024_01_01_000000_failure', "DB::statement('invalid SQL');");
        $this->command()->assertFailed();
        $this->assertSame(0, DB::table('migrations')->count());
    }

    public function test_recovers_the_actual_users_migration_without_losing_data(): void
    {
        $path = 'database/migrations/2024_01_01_000000_create_users_table.php';
        (require base_path($path))->up();
        DB::table('users')->insert(['name' => 'Teste', 'login' => 'teste', 'barcode' => 123, 'password' => 'hash']);
        $this->command(['--path' => [$path]])->assertSuccessful();
        $this->assertSame(0, DB::table('migrations')->value('batch'));
        $this->assertSame('Teste', DB::table('users')->value('name'));
    }

    public function test_missing_foreign_key_blocks_registration(): void
    {
        Schema::create('parents', fn (Blueprint $table) => $table->id());
        Schema::create('children', function (Blueprint $table) {
            $table->id();
            $table->foreignId('parent_id');
        });
        $this->migration('2024_01_01_000000_children', "Schema::create('children', function (Blueprint \$table) { \$table->id(); \$table->foreignId('parent_id')->constrained('parents')->cascadeOnDelete(); });");
        $this->command()->assertFailed();
        $this->assertFalse(Schema::hasTable('migrations'));
    }

    public function test_database_option_uses_only_the_selected_connection(): void
    {
        config(['database.connections.reconcile_test' => config('database.connections.sqlite')]);
        DB::connection('reconcile_test')->getSchemaBuilder()->create('legacy', fn (Blueprint $table) => $table->id());
        $this->migration('2024_01_01_000000_legacy', "Schema::create('legacy', function (Blueprint \$table) { \$table->id(); });");
        $this->command(['--database' => 'reconcile_test'])->assertSuccessful();
        $this->assertSame(0, DB::connection('reconcile_test')->table('migrations')->value('batch'));
        $this->assertFalse(Schema::hasTable('migrations'));
        $this->assertSame('sqlite', DB::getDefaultConnection());
    }

    public function test_mysql_implicit_auto_increment_commands_do_not_block_existing_users(): void
    {
        $migration = require database_path('migrations/2024_01_01_000000_create_users_table.php');
        $migration->up();
        $mysql = $this->mysqlCompilationConnection();
        $inspector = app(ExistingMigrationInspector::class);
        $blueprints = $inspector->blueprints($migration, $mysql);

        $this->assertContains('AutoIncrementStartingValues', array_map(fn ($command) => $command->name, $blueprints[0]->getCommands()));
        $this->assertTrue($inspector->alreadyExists($blueprints, DB::connection()));
    }

    public function test_mysql_explicit_auto_increment_start_still_requires_manual_verification(): void
    {
        Schema::create('legacy', fn (Blueprint $table) => $table->id());
        $blueprint = new Blueprint($this->mysqlCompilationConnection(), 'legacy');
        $blueprint->create();
        $blueprint->id()->from(1000);
        $blueprint->toSql();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('AutoIncrementStartingValues exige conferência manual');
        app(ExistingMigrationInspector::class)->alreadyExists([$blueprint], DB::connection());
    }

    private function mysqlCompilationConnection(): MySqlConnection
    {
        $connection = new MySqlConnection(fn () => throw new RuntimeException('O teste não deve conectar ao MySQL.'), '', '', ['version' => '8.0.36']);
        $connection->useDefaultSchemaGrammar();

        return $connection;
    }

    public function test_recovers_product_compositions_with_the_known_variation_replacement(): void
    {
        $path = $this->productCompositionVariationSchema();
        $this->command(['--path' => [$path], '--dry-run' => true])->assertSuccessful();
        $this->assertFalse(Schema::hasTable('migrations'));
        $this->command(['--path' => [$path]])->assertSuccessful();
        $this->assertSame(0, DB::table('migrations')->value('batch'));
        $this->assertFalse(Schema::hasIndex('product_supply_compositions', ['product_id', 'supply_id'], 'unique'));
        $this->assertTrue(Schema::hasIndex('product_supply_compositions', ['product_variation_id', 'supply_variation_id'], 'unique'));
    }

    public function test_missing_replacement_unique_is_not_treated_as_an_evolved_schema(): void
    {
        $path = $this->productCompositionVariationSchema(unique: false);
        $this->command(['--path' => [$path]])->assertFailed();
        $this->assertFalse(Schema::hasTable('migrations'));
    }

    public function test_replacement_unique_without_its_foreign_keys_is_rejected(): void
    {
        $path = $this->productCompositionVariationSchema(foreignKeys: false);
        $this->command(['--path' => [$path]])->assertFailed();
        $this->assertFalse(Schema::hasTable('migrations'));
    }

    private function productCompositionVariationSchema(bool $unique = true, bool $foreignKeys = true): string
    {
        foreach (['produtos_vhsys', 'supplies', 'product_variations', 'supply_variations'] as $table) {
            Schema::create($table, fn (Blueprint $blueprint) => $blueprint->id());
        }
        $path = 'database/migrations/2026_07_21_000001_create_product_supply_compositions_table.php';
        (require base_path($path))->up();
        Schema::table('product_supply_compositions', function (Blueprint $table) use ($unique, $foreignKeys) {
            $table->dropUnique(['product_id', 'supply_id']);
            $product = $table->foreignId('product_variation_id')->nullable();
            $supply = $table->foreignId('supply_variation_id')->nullable();
            if ($foreignKeys) {
                $product->constrained('product_variations')->cascadeOnDelete();
                $supply->constrained('supply_variations')->restrictOnDelete();
            }
            $table->index(['product_variation_id', 'supply_variation_id'], 'product_composition_variations_idx');
            if ($unique) {
                $table->unique(['product_variation_id', 'supply_variation_id'], 'product_variation_supply_variation_unique');
            }
        });

        return $path;
    }

    public function test_recovers_stock_reservations_with_the_known_variation_replacement(): void
    {
        foreach (['products', 'produtos_vhsys', 'supplies', 'users', 'production_product_variations', 'supply_variations'] as $table) {
            Schema::create($table, fn (Blueprint $blueprint) => $blueprint->id());
        }
        $path = 'database/migrations/2026_07_30_000002_create_stock_reservations_table.php';
        (require base_path($path))->up();
        Schema::table('stock_reservations', function (Blueprint $table) {
            $table->dropUnique(['production_product_id', 'supply_id']);
            $table->foreignId('production_product_variation_id')->nullable()->constrained('production_product_variations')->nullOnDelete();
            $table->foreignId('supply_variation_id')->nullable()->constrained('supply_variations')->restrictOnDelete();
            $table->unique(['production_product_variation_id', 'supply_variation_id'], 'reservation_allocation_variation_unique');
        });
        $this->command(['--path' => [$path]])->assertSuccessful();
        $this->assertSame(0, DB::table('migrations')->value('batch'));
    }
}
