<?php

declare(strict_types=1);

use GouveaTech\Core\Application\Application;
use GouveaTech\Core\Application\ApplicationState;
use GouveaTech\Core\Lifecycle\WorkUnitType;
use GouveaTech\DataLayer\Connection;
use GouveaTech\DataLayer\ConnectionConfig;
use GouveaTech\DataLayer\Exception\QueryException;
use GouveaTech\Persistence\Connection\ConnectionRegistry;
use GouveaTech\Persistence\Migration\MigrationRunner;
use GouveaTech\Persistence\Provider\PersistenceServiceProvider;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

$application = new Application();
$application->registerProvider(new PersistenceServiceProvider([
    'default' => ConnectionConfig::sqlite(':memory:'),
]));

try {
    $application->boot();
    $application->run(WorkUnitType::CLI_COMMAND, static function () use ($application): void {
        $connections = $application->container()->get(ConnectionRegistry::class);
        if (!$connections instanceof ConnectionRegistry) {
            throw new RuntimeException('The persistence provider did not register its scoped connection registry.');
        }

        $runner = new MigrationRunner($connections, dirname(__DIR__) . '/migrations');
        $applied = $runner->migrate();
        $connection = $connections->connection();
        $connection->transaction(static function (Connection $connection): void {
            $connection->table('notes')->insert(['id' => 1, 'body' => 'Synthetic persistence demo']);
            $connection->table('notes')->where('id', '=', 1)->update(['body' => 'Transaction committed']);
        });

        $note = $connection->table('notes')->where('id', '=', 1)->first();
        if ($note === null || ($note['body'] ?? null) !== 'Transaction committed') {
            throw new RuntimeException('The DataLayer CRUD example did not return the expected synthetic row.');
        }

        try {
            $connection->executeStatement('INSERT INTO table_that_does_not_exist (id) VALUES (1)');
        } catch (QueryException) {
            echo "A database error was handled without printing driver diagnostics." . PHP_EOL;
        }

        echo 'Applied migrations: ' . ($applied === [] ? 'none' : implode(', ', $applied)) . PHP_EOL;
        echo 'CRUD and transaction result: ' . $note['body'] . PHP_EOL;
    }, 'persistence.demo');
} finally {
    if ($application->state() === ApplicationState::RUNNING) {
        $application->shutdown();
    }
}
