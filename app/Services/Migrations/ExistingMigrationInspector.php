<?php

namespace App\Services\Migrations;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use ReflectionMethod;
use RuntimeException;

class ExistingMigrationInspector
{
    // Replacements made by 2026_08_04_000001_add_stock_and_product_variations.
    // These constraints are intentionally different from the original schema.
    private const VARIATION_UNIQUE_REPLACEMENTS = [
        'product_supply_compositions' => [
            'original' => ['product_id', 'supply_id'],
            'replacement' => ['product_variation_id', 'supply_variation_id'],
            'references' => [
                'product_variation_id' => ['product_variations', 'cascade'],
                'supply_variation_id' => ['supply_variations', 'restrict'],
            ],
        ],
        'stock_reservations' => [
            'original' => ['production_product_id', 'supply_id'],
            'replacement' => ['production_product_variation_id', 'supply_variation_id'],
            'references' => [
                'production_product_variation_id' => ['production_product_variations', 'set null'],
                'supply_variation_id' => ['supply_variations', 'restrict'],
            ],
        ],
    ];

    /**
     * Only inspect literal Schema::create calls with declarative Blueprint chains.
     * Never run arbitrary migration code to discover what it does.
     *
     * @return array<Blueprint>|null
     */
    public function blueprints(Migration $migration, Connection $connection): ?array
    {
        $method = new ReflectionMethod($migration, 'up');
        $source = implode('', array_slice(file($method->getFileName()), $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1));
        $source = implode('', array_map(fn ($token) => is_array($token)
            ? (in_array($token[0], [T_OPEN_TAG, T_COMMENT, T_DOC_COMMENT]) ? '' : $token[1])
            : $token, token_get_all('<?php '.$source)));

        if (! preg_match('/function\s+up\s*\(\s*\)\s*(?::\s*void)?\s*\{(.*)\}\s*$/s', $source, $body)) {
            return null;
        }

        $create = '/\G\s*Schema::create\(\s*[\'"]\w+[\'"]\s*,\s*function\s*\(\s*Blueprint\s+\$table\s*\)\s*(?::\s*void)?\s*\{([^{}]*)\}\s*\)\s*;/s';
        $literal = '\'(?:\\\\.|[^\'\\\\])*\'|"(?:\\\\.|[^"\\\\$])*"|[0-9.,\s\[\]-]|\b(?:true|false|null)\b';
        $chain = '/\G\s*\$table(?:->\w+\((?:'.$literal.')*\))+\s*;/s';
        $offset = 0;
        $count = 0;

        while (preg_match($create, $body[1], $match, 0, $offset)) {
            $columnOffset = 0;
            while (preg_match($chain, $match[1], $column, 0, $columnOffset)) {
                $columnOffset += strlen($column[0]);
            }
            if (trim(substr($match[1], $columnOffset)) !== '') {
                return null;
            }
            $offset += strlen($match[0]);
            $count++;
        }

        if ($count === 0 || trim(substr($body[1], $offset)) !== '') {
            return null;
        }

        $collector = new class($connection)
        {
            public array $blueprints = [];

            public function __construct(private Connection $connection) {}

            public function create(string $table, Closure $callback): void
            {
                $blueprint = new Blueprint($this->connection, $table);
                $blueprint->create();
                $callback($blueprint);
                // Expand implicit primary/unique/index commands without executing SQL.
                $blueprint->toSql();
                $this->blueprints[] = $blueprint;
            }
        };

        $originalInstance = app()->isShared('db.schema') ? Schema::getFacadeRoot() : null;
        try {
            Schema::swap($collector);
            $migration->up();
        } finally {
            // Schema normally resolves afresh for each connection. Restoring a
            // concrete builder would pin later migrations to the wrong database.
            Schema::clearResolvedInstance('db.schema');
            app()->forgetInstance('db.schema');
            if ($originalInstance !== null) {
                app()->instance('db.schema', $originalInstance);
            }
        }

        return $collector->blueprints;
    }

    /** Return true only when every table, column, index and foreign key exists. */
    public function alreadyExists(array $blueprints, Connection $connection): bool
    {
        $schema = $connection->getSchemaBuilder();
        $existing = array_filter($blueprints, fn (Blueprint $table) => $schema->hasTable($table->getTable()));

        if ($existing === []) {
            return false;
        }
        if (count($existing) !== count($blueprints)) {
            throw new RuntimeException('Migration parcialmente aplicada: algumas tabelas existem e outras não. Corrija a estrutura antes de continuar.');
        }

        foreach ($blueprints as $blueprint) {
            $table = $blueprint->getTable();
            $columns = $schema->getColumnListing($table);
            foreach ($blueprint->getColumns() as $column) {
                if (! in_array($column->name, $columns, true)) {
                    throw new RuntimeException("Tabela {$table} incompleta: coluna {$column->name} ausente.");
                }
            }

            $indexes = $schema->getIndexes($table);
            $foreignKeys = $schema->getForeignKeys($table);
            foreach ($blueprint->getColumns() as $column) {
                if ($column->autoIncrement && ! array_filter($indexes, fn ($index) => $index['primary'] && in_array($column->name, $index['columns'], true))) {
                    throw new RuntimeException("Tabela {$table} incompleta: chave primária de {$column->name} ausente.");
                }
            }
            foreach ($blueprint->getCommands() as $command) {
                // MySQL adds this command to every column, even when it emits no SQL.
                // An explicit starting value still requires manual verification.
                if ($command->name === 'AutoIncrementStartingValues'
                    && (! $command->column->autoIncrement
                        || ! $command->column->get('startingValue', $command->column->get('from')))) {
                    continue;
                }

                if (in_array($command->name, ['primary', 'unique', 'index'], true)) {
                    $found = array_filter($indexes, fn ($index) => $index['columns'] === $command->columns
                        && ($command->name !== 'primary' || $index['primary'])
                        && ($command->name !== 'unique' || $index['unique']));
                    if ($found === [] && $command->name === 'unique'
                        && $this->hasVariationUniqueReplacement($table, $command->columns, $indexes, $foreignKeys, $connection)) {
                        continue;
                    }
                    if ($found === []) {
                        throw new RuntimeException("Tabela {$table} incompleta: índice {$command->index} ausente ou incompatível.");
                    }
                } elseif ($command->name === 'foreign') {
                    $found = array_filter($foreignKeys, fn ($key) => $key['columns'] === $command->columns
                        && $key['foreign_table'] === $connection->getTablePrefix().$command->on
                        && $key['foreign_columns'] === (array) $command->references
                        && (! $command->onDelete || strtolower($key['on_delete']) === strtolower($command->onDelete))
                        && (! $command->onUpdate || strtolower($key['on_update']) === strtolower($command->onUpdate)));
                    if ($found === []) {
                        throw new RuntimeException("Tabela {$table} incompleta: chave estrangeira {$command->index} ausente ou incompatível.");
                    }
                } elseif (! in_array($command->name, ['create', 'comment'], true)) {
                    throw new RuntimeException("Tabela {$table}: operação {$command->name} exige conferência manual.");
                }
            }
        }

        return true;
    }

    private function hasVariationUniqueReplacement(string $table, array $columns, array $indexes, array $foreignKeys, Connection $connection): bool
    {
        $rule = self::VARIATION_UNIQUE_REPLACEMENTS[$table] ?? null;
        if ($rule === null || $rule['original'] !== $columns) {
            return false;
        }
        if (! array_filter($indexes, fn ($index) => $index['unique'] && $index['columns'] === $rule['replacement'])) {
            return false;
        }
        foreach ($rule['references'] as $column => [$target, $onDelete]) {
            if (! array_filter($foreignKeys, fn ($key) => $key['columns'] === [$column]
                && $key['foreign_table'] === $connection->getTablePrefix().$target
                && $key['foreign_columns'] === ['id']
                && strtolower($key['on_delete']) === $onDelete)) {
                return false;
            }
        }

        return true;
    }
}
