<?php

namespace App\Console\Commands;

use App\Services\Migrations\ExistingMigrationInspector;
use Illuminate\Console\Command;
use Illuminate\Console\ConfirmableTrait;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Support\Str;
use Throwable;

class ReconcileMigrationsCommand extends Command
{
    use ConfirmableTrait;

    protected $signature = 'migrate:reconcile
        {--database= : Conexão do banco de dados}
        {--path=* : Caminhos de migrations relativos à raiz da aplicação}
        {--dry-run : Mostra os registros recuperáveis até a primeira migration que precisa executar, sem gravar}
        {--force : Permite execução em produção}';

    protected $description = 'Recupera o histórico de tabelas existentes e executa as migrations pendentes';

    public function handle(Migrator $migrator, ExistingMigrationInspector $inspector): int
    {
        if (! $this->option('dry-run') && ! $this->confirmToProceed()) {
            return self::FAILURE;
        }

        return $migrator->usingConnection($this->option('database'), function () use ($migrator, $inspector) {
            $repository = $migrator->getRepository();
            $dryRun = (bool) $this->option('dry-run');
            $ran = $repository->repositoryExists() ? $repository->getRan() : [];
            $paths = $this->option('path')
                ? array_map(fn ($path) => base_path($path), $this->option('path'))
                : array_merge($migrator->paths(), [database_path('migrations')]);
            $files = $migrator->getMigrationFiles($paths);
            $pending = array_diff_key($files, array_flip($ran));
            $migrator->setOutput($this->output);

            $this->warn('Recuperação confere nomes de colunas, índices e chaves estrangeiras; tipos, defaults e dados não são comparados.');

            foreach ($pending as $name => $file) {
                try {
                    $class = Str::studly(implode('_', array_slice(explode('_', $name), 4)));
                    $loaded = class_exists($class) ? null : (static fn ($path) => require $path)($file);
                    $migration = $loaded instanceof Migration ? $loaded : $migrator->resolve($name);
                    if (! $migration->shouldRun()) {
                        $this->line("Ignorada por shouldRun: {$name}");

                        continue;
                    }
                    $connection = $migrator->resolveConnection($migration->getConnection());
                    $blueprints = $inspector->blueprints($migration, $connection);
                    $exists = $blueprints !== null && $inspector->alreadyExists($blueprints, $connection);

                    if ($dryRun) {
                        $this->line(($exists ? 'Registraria no lote 0: ' : 'Executaria: ').$name);
                        if (! $exists) {
                            $this->line('Prévia interrompida aqui: as próximas verificações dependem dessa execução.');

                            return self::SUCCESS;
                        }

                        continue;
                    }

                    if (! $repository->repositoryExists()) {
                        $repository->createRepository();
                    }
                    if ($exists) {
                        $repository->log($name, 0);
                        $this->info("Registrada no lote 0 (estrutura existente): {$name}");
                    } else {
                        $this->line("Executando: {$name}");
                        $migrator->runPending([$file]);
                    }
                } catch (Throwable $exception) {
                    $this->error("Interrompido em {$name}: {$exception->getMessage()}");
                    $this->warn('Esta migration não foi registrada como concluída.');

                    return self::FAILURE;
                }
            }

            $this->info($dryRun ? 'Prévia concluída. Nenhuma alteração realizada.' : 'Histórico reconciliado. Nenhuma migration pendente.');

            return self::SUCCESS;
        });
    }
}
