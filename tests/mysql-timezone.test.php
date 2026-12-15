<?php

// Smoke test opt-in: usa somente tabelas TEMPORARY da conexão e não altera dados reais.
require __DIR__.'/../vendor/autoload.php';

use App\Models\Stage_log;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Connectors\MySqlConnector;

$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (! $app->environment(['local', 'testing'])) {
    throw new RuntimeException('Execute este teste somente em ambiente local ou de testes.');
}

function expectTimezoneValue(mixed $expected, mixed $actual): void
{
    if ($expected !== $actual) {
        throw new RuntimeException('Resultado inesperado: '.json_encode(['expected' => $expected, 'actual' => $actual]));
    }
}

$initCommandOption = defined('Pdo\\Mysql::ATTR_INIT_COMMAND')
    ? constant('Pdo\\Mysql::ATTR_INIT_COMMAND')
    : PDO::MYSQL_ATTR_INIT_COMMAND;

foreach (['mysql', 'mariadb'] as $driver) {
    $config = config('database.connections.'.$driver);
    expectTimezoneValue('+00:00', $config['timezone'] ?? null);

    // Simula sessões inicialmente em fusos diferentes antes da configuração Laravel.
    foreach (['+00:00', '-03:00', '+05:30'] as $initialTimezone) {
        $config['options'][$initCommandOption] = "SET time_zone = '{$initialTimezone}'";
        $pdo = (new MySqlConnector)->connect($config);
        expectTimezoneValue('+00:00', $pdo->query('SELECT @@session.time_zone')->fetchColumn());
        $pdo->exec('CREATE TEMPORARY TABLE linea_timezone_probe (id INT PRIMARY KEY, started_at TIMESTAMP NULL, stopped_at TIMESTAMP NULL)');

        try {
            $insert = $pdo->prepare('INSERT INTO linea_timezone_probe (id, started_at, stopped_at) VALUES (?, ?, ?)');
            $insert->execute([1, '2026-09-29 07:07:16', '2026-09-29 07:07:22']);
            $row = $pdo->query('SELECT * FROM linea_timezone_probe WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
            $log = (new Stage_log)->setRawAttributes($row, true);
            expectTimezoneValue('2026-09-29T10:07:16.000000Z', $log->started_at->toISOString());
            expectTimezoneValue('2026-09-29T10:07:22.000000Z', $log->stopped_at->toISOString());
            expectTimezoneValue('07:07:16', $log->started_at->format('H:i:s'));
            expectTimezoneValue(6, (int) $log->started_at->diffInSeconds($log->stopped_at));
            echo "OK: {$driver}, sessão inicial {$initialTimezone}, início/fim locais 07:07:16/07:07:22, duração 6s\n";
        } finally {
            $pdo->exec('DROP TEMPORARY TABLE IF EXISTS linea_timezone_probe');
        }
    }
}
