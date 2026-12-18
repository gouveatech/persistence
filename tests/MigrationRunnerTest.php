<?php

declare(strict_types=1);

namespace GouveaTech\Persistence\Tests;

use GouveaTech\DataLayer\Connection;
use GouveaTech\Persistence\Exception\MigrationChecksumMismatchException;
use GouveaTech\Persistence\Exception\MigrationExecutionException;
use GouveaTech\Persistence\Exception\MigrationLockException;
use GouveaTech\Persistence\Exception\MissingMigrationException;
use GouveaTech\Persistence\Migration\MigrationDiscoverer;
use GouveaTech\Persistence\Migration\MigrationRunner;
use GouveaTech\Persistence\Tests\Support\PersistenceTestCase;

final class MigrationRunnerTest extends PersistenceTestCase
{
    public function test_applies_pending_migrations_in_deterministic_order_and_skips_them_on_rerun(): void
    {
        $directory = $this->migrationDirectory();
        $this->writeMigration(
            $directory,
            '20261218000002',
            'append_second',
            ["INSERT INTO migration_events (id, label) VALUES (2, 'second')"],
            ["DELETE FROM migration_events WHERE id = 2"],
        );
        $this->writeMigration(
            $directory,
            '20261218000001',
            'create_events',
            [
                'CREATE TABLE migration_events (id INTEGER PRIMARY KEY, label VARCHAR(32) NOT NULL)',
                "INSERT INTO migration_events (id, label) VALUES (1, 'first')",
            ],
            ['DROP TABLE IF EXISTS migration_events'],
        );
        $registry = $this->sqliteRegistry($this->temporaryRoot . DIRECTORY_SEPARATOR . 'sqlite.db');

        try {
            $runner = new MigrationRunner($registry, $directory);
            self::assertSame(
                ['20261218000001_create_events', '20261218000002_append_second'],
                $runner->migrate(),
            );
            self::assertSame([], $runner->migrate());
            self::assertSame(
                [['label' => 'first'], ['label' => 'second']],
                $registry->connection()->select('SELECT label FROM migration_events ORDER BY id'),
            );
            self::assertSame(2, $this->scalarCount(
                $registry->connection()->scalar('SELECT COUNT(*) FROM gouveatech_schema_migrations'),
            ));
        } finally {
            $registry->close();
        }
    }

    public function test_rollback_removes_the_latest_record_and_can_be_reapplied(): void
    {
        $directory = $this->migrationDirectory();
        $this->writeMigration(
            $directory,
            '20261218000003',
            'create_rollback_probe',
            ['CREATE TABLE rollback_probe (id INTEGER PRIMARY KEY)'],
            ['DROP TABLE IF EXISTS rollback_probe'],
        );
        $registry = $this->sqliteRegistry($this->temporaryRoot . DIRECTORY_SEPARATOR . 'rollback.db');

        try {
            $runner = new MigrationRunner($registry, $directory);
            self::assertSame(['20261218000003_create_rollback_probe'], $runner->migrate());
            self::assertSame('20261218000003_create_rollback_probe', $runner->rollbackLast());
            self::assertNull($runner->rollbackLast());
            self::assertSame(['20261218000003_create_rollback_probe'], $runner->migrate());
            self::assertSame([['name' => 'rollback_probe']], $registry->connection()->select(
                "SELECT name FROM sqlite_master WHERE type = 'table' AND name = :name",
                ['name' => 'rollback_probe'],
            ));
        } finally {
            $registry->close();
        }
    }

    public function test_rollback_last_uses_highest_version_with_sqlite_collation(): void
    {
        $firstId = '20261218060101_a1';
        $secondId = '20261218060101_a_';
        $directory = $this->migrationDirectory();
        $registry = $this->sqliteRegistry();
        $connection = $registry->connection();
        $connection->executeStatement('CREATE TABLE rollback_order_events (migration_id VARCHAR(191) PRIMARY KEY)');
        $this->writeMigration(
            $directory,
            '20261218060101',
            'a1',
            ["INSERT INTO rollback_order_events (migration_id) VALUES ('" . $firstId . "')"],
            ["DELETE FROM rollback_order_events WHERE migration_id = '" . $firstId . "'"],
        );
        $this->writeMigration(
            $directory,
            '20261218060101',
            'a_',
            ["INSERT INTO rollback_order_events (migration_id) VALUES ('" . $secondId . "')"],
            ["DELETE FROM rollback_order_events WHERE migration_id = '" . $secondId . "'"],
        );

        try {
            $runner = new MigrationRunner($registry, $directory);
            self::assertSame([$firstId, $secondId], $runner->migrate());
            self::assertSame($secondId, $runner->rollbackLast());
            self::assertSame(
                [$firstId],
                array_column($connection->select('SELECT migration_id FROM rollback_order_events ORDER BY migration_id'), 'migration_id'),
            );
        } finally {
            $registry->close();
        }
    }

    public function test_changed_applied_migration_is_rejected_by_checksum(): void
    {
        $directory = $this->migrationDirectory();
        $path = $this->writeMigration(
            $directory,
            '20261218000004',
            'checksum_probe',
            ['CREATE TABLE checksum_probe (id INTEGER PRIMARY KEY)'],
            ['DROP TABLE IF EXISTS checksum_probe'],
        );
        $registry = $this->sqliteRegistry($this->temporaryRoot . DIRECTORY_SEPARATOR . 'checksum.db');

        try {
            $runner = new MigrationRunner($registry, $directory);
            $runner->migrate();
            self::assertNotFalse(file_put_contents($path, PHP_EOL, FILE_APPEND));

            $this->expectException(MigrationChecksumMismatchException::class);
            $runner->migrate();
        } finally {
            $registry->close();
        }
    }

    public function test_applied_migration_missing_from_directory_is_rejected(): void
    {
        $directory = $this->migrationDirectory();
        $path = $this->writeMigration(
            $directory,
            '20261218000005',
            'missing_probe',
            ['CREATE TABLE missing_probe (id INTEGER PRIMARY KEY)'],
            ['DROP TABLE IF EXISTS missing_probe'],
        );
        $registry = $this->sqliteRegistry($this->temporaryRoot . DIRECTORY_SEPARATOR . 'missing.db');

        try {
            $runner = new MigrationRunner($registry, $directory);
            $runner->migrate();
            self::assertTrue(unlink($path));

            $this->expectException(MissingMigrationException::class);
            $runner->migrate();
        } finally {
            $registry->close();
        }
    }

    public function test_failed_sqlite_migration_rolls_back_ddl_and_history(): void
    {
        $directory = $this->migrationDirectory();
        $this->writeMigration(
            $directory,
            '20261218000006',
            'failed_probe',
            ['CREATE TABLE failed_probe (id INTEGER PRIMARY KEY)'],
            ['DROP TABLE IF EXISTS failed_probe'],
            true,
        );
        $database = $this->temporaryRoot . DIRECTORY_SEPARATOR . 'failure.db';
        $registry = $this->sqliteRegistry($database);

        try {
            $runner = new MigrationRunner($registry, $directory);
            try {
                $runner->migrate();
                self::fail('The synthetic migration failure was not propagated.');
            } catch (MigrationExecutionException $failure) {
                self::assertSame(
                    'Migration \'20261218000006_failed_probe\' failed. Inspect the database state before retrying.',
                    $failure->getMessage(),
                );
                self::assertStringNotContainsString('synthetic migration failure', $failure->getMessage());
            }
        } finally {
            $registry->close();
        }

        $verify = $this->sqliteRegistry($database);
        try {
            self::assertSame([], $verify->connection()->select(
                "SELECT name FROM sqlite_master WHERE type = 'table' AND name = :name",
                ['name' => 'failed_probe'],
            ));
            self::assertSame([], $verify->connection()->select(
                "SELECT name FROM sqlite_master WHERE type = 'table' AND name = :name",
                ['name' => 'gouveatech_schema_migrations'],
            ));
        } finally {
            $verify->close();
        }
    }

    public function test_data_layer_transaction_preserves_existing_rows_after_failure(): void
    {
        $registry = $this->sqliteRegistry();
        $connection = $registry->connection();

        try {
            $connection->executeStatement(
                'CREATE TABLE transaction_probe (id INTEGER PRIMARY KEY, label VARCHAR(32) NOT NULL)',
            );
            $connection->table('transaction_probe')->insert(['id' => 1, 'label' => 'preserved']);

            try {
                $connection->transaction(static function (Connection $connection): void {
                    $connection->table('transaction_probe')->insert(['id' => 2, 'label' => 'rolled back']);
                    throw new \RuntimeException('synthetic transaction failure');
                });
            } catch (\RuntimeException $failure) {
                self::assertSame('synthetic transaction failure', $failure->getMessage());
            }

            self::assertSame(
                [['label' => 'preserved']],
                $connection->select('SELECT label FROM transaction_probe ORDER BY id'),
            );
        } finally {
            $registry->close();
        }
    }

    public function test_sqlite_writer_lock_rejects_a_concurrent_migration_runner(): void
    {
        $directory = $this->migrationDirectory();
        $this->writeMigration(
            $directory,
            '20261218000007',
            'lock_probe',
            ['CREATE TABLE lock_probe (id INTEGER PRIMARY KEY)'],
            ['DROP TABLE IF EXISTS lock_probe'],
        );
        $database = $this->temporaryRoot . DIRECTORY_SEPARATOR . 'locked.db';
        $first = $this->sqliteRegistry($database);
        $second = $this->sqliteRegistry($database);

        try {
            $first->connection()->executeStatement('BEGIN IMMEDIATE');
            $runner = new MigrationRunner($second, $directory, lockTimeoutSeconds: 0);
            $this->expectException(MigrationLockException::class);
            $runner->migrate();
        } finally {
            try {
                $first->connection()->executeStatement('ROLLBACK');
            } catch (\Throwable) {
                // The connection may already have released the lock after a failed begin.
            }
            $first->close();
            $second->close();
        }
    }

    public function test_discovery_rejects_non_versioned_file_names(): void
    {
        $directory = $this->migrationDirectory();
        $path = $directory . DIRECTORY_SEPARATOR . 'migration.php';
        self::assertNotFalse(file_put_contents($path, '<?php return null;'));

        $this->expectException(\GouveaTech\Persistence\Exception\MigrationDiscoveryException::class);
        (new MigrationDiscoverer())->discover($directory);
    }
}
