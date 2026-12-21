<?php

declare(strict_types=1);

/*
 * Child process for the concurrency tests. Prints one JSON object and exits.
 *
 *   worker.php migrate  <engine> <sqlite-path> <migration-directory>
 *   worker.php deadlock <engine> <sqlite-path> <table> <first-id> <second-id> <flag-directory> <marker-file>
 */

use GouveaTech\DataLayer\Connection;
use GouveaTech\Persistence\Connection\ConnectionFactory;
use GouveaTech\Persistence\Connection\ConnectionRegistry;
use GouveaTech\Persistence\Migration\MigrationRunner;
use GouveaTech\Persistence\Tests\Support\IntegrationDatabase;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

$arguments = $_SERVER['argv'] ?? [];
$argument = static function (int $index) use ($arguments): string {
    $value = is_array($arguments) ? ($arguments[$index] ?? null) : null;
    if (!is_string($value)) {
        throw new RuntimeException('Missing worker argument #' . $index . '.');
    }

    return $value;
};

try {
    $mode = $argument(1);
    $engine = $argument(2);
    if (!in_array($engine, ['mysql', 'pgsql', 'sqlite'], true)) {
        throw new RuntimeException('Unknown engine.');
    }
    $registry = new ConnectionRegistry(new ConnectionFactory([
        'default' => IntegrationDatabase::config($engine, $argument(3)),
    ]));

    if ($mode === 'migrate') {
        $applied = (new MigrationRunner($registry, $argument(4), null, 30))->migrate();
        echo json_encode(['applied' => $applied, 'error' => null]), "\n";
        exit(0);
    }

    if ($mode === 'deadlock') {
        $table = $argument(4);
        $first = (int) $argument(5);
        $second = (int) $argument(6);
        $flags = $argument(7);
        $marker = $argument(8);
        $manager = $registry->transactions();
        $attempts = 0;

        $manager->transaction(function (Connection $db) use ($manager, $table, $first, $second, $flags, $marker, &$attempts): void {
            $attempts++;
            $quoted = $db->quoteIdentifier($table);
            $db->executeStatement('UPDATE ' . $quoted . ' SET counter = counter + 1 WHERE id = ?', [$first]);
            touch($flags . DIRECTORY_SEPARATOR . 'locked-' . $first);
            // Wait until the other process holds the row we need next, so the two lock orders cross.
            $deadline = microtime(true) + 10;
            while (!is_file($flags . DIRECTORY_SEPARATOR . 'locked-' . $second) && microtime(true) < $deadline) {
                usleep(10_000);
            }
            usleep(100_000);
            $db->executeStatement('UPDATE ' . $quoted . ' SET counter = counter + 1 WHERE id = ?', [$second]);
            $manager->afterCommit(static function () use ($marker, $first): void {
                file_put_contents($marker, 'committed by ' . $first . "\n", FILE_APPEND | LOCK_EX);
            });
        }, 5);

        echo json_encode(['attempts' => $attempts, 'error' => null]), "\n";
        exit(0);
    }

    throw new RuntimeException('Unknown worker mode.');
} catch (Throwable $failure) {
    $chain = [];
    for ($current = $failure; $current !== null; $current = $current->getPrevious()) {
        $chain[] = $current::class . ': ' . $current->getMessage();
    }
    echo json_encode(['error' => $chain]), "\n";
    exit(1);
}
