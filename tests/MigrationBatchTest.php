<?php

declare(strict_types=1);

namespace GouveaTech\Persistence\Tests;

use GouveaTech\DataLayer\Connection;
use GouveaTech\Persistence\Exception\MigrationExecutionException;
use GouveaTech\Persistence\Migration\MigrationRunner;
use GouveaTech\Persistence\Schema\SchemaBuilder;
use GouveaTech\Persistence\Tests\Support\PersistenceTestCase;

final class MigrationBatchTest extends PersistenceTestCase
{
    /** @return list<string> */
    private function tables(Connection $connection): array
    {
        $names = [];
        foreach ($connection->select("SELECT name FROM sqlite_master WHERE type = 'table' AND name LIKE 'probe_%' ORDER BY name") as $row) {
            $names[] = is_string($row['name'] ?? null) ? $row['name'] : '';
        }

        return $names;
    }

    private function migration(string $directory, string $timestamp, string $table): void
    {
        $this->writeMigration($directory, $timestamp, 'create_' . $table, ['CREATE TABLE ' . $table . ' (id INTEGER)'], ['DROP TABLE ' . $table]);
    }

    public function test_rollback_batch_undoes_exactly_the_latest_migrate_call(): void
    {
        $registry = $this->sqliteRegistry($this->temporaryRoot . DIRECTORY_SEPARATOR . 'batches.sqlite');
        $directory = $this->migrationDirectory();
        $runner = new MigrationRunner($registry, $directory);
        $connection = $registry->connection();

        $this->migration($directory, '20261221000001', 'probe_a');
        $this->migration($directory, '20261221000002', 'probe_b');
        self::assertSame(['20261221000001_create_probe_a', '20261221000002_create_probe_b'], $runner->migrate());

        $this->migration($directory, '20261221000003', 'probe_c');
        $this->migration($directory, '20261221000004', 'probe_d');
        self::assertSame(['20261221000003_create_probe_c', '20261221000004_create_probe_d'], $runner->migrate());
        self::assertSame([], $runner->migrate(), 'An empty migrate() must not create a batch.');

        $batches = $connection->select('SELECT migration_id, batch FROM gouveatech_schema_migrations ORDER BY migration_id');
        self::assertSame([1, 1, 2, 2], array_map(static fn (array $row): mixed => $row['batch'], $batches));

        self::assertSame(['20261221000004_create_probe_d', '20261221000003_create_probe_c'], $runner->rollbackBatch());
        self::assertSame(['probe_a', 'probe_b'], $this->tables($connection));

        $this->migration($directory, '20261221000005', 'probe_e');
        self::assertSame(
            ['20261221000003_create_probe_c', '20261221000004_create_probe_d', '20261221000005_create_probe_e'],
            $runner->migrate(),
        );
        self::assertSame('20261221000005_create_probe_e', $runner->rollbackLast());
        self::assertSame(['20261221000004_create_probe_d', '20261221000003_create_probe_c'], $runner->rollbackBatch());
        self::assertSame(['20261221000002_create_probe_b', '20261221000001_create_probe_a'], $runner->rollbackBatch());
        self::assertSame([], $runner->rollbackBatch());
        self::assertSame([], $this->tables($connection));
    }

    public function test_a_failing_down_leaves_the_sqlite_batch_untouched(): void
    {
        $registry = $this->sqliteRegistry($this->temporaryRoot . DIRECTORY_SEPARATOR . 'failing.sqlite');
        $directory = $this->migrationDirectory();
        $runner = new MigrationRunner($registry, $directory);
        $this->migration($directory, '20261221000001', 'probe_a');
        $this->writeMigration($directory, '20261221000002', 'broken_down', ['CREATE TABLE probe_b (id INTEGER)'], ['DROP TABLE probe_missing']);
        $runner->migrate();

        try {
            $runner->rollbackBatch();
            self::fail('The failing down() was swallowed.');
        } catch (MigrationExecutionException) {
        }
        self::assertSame(['probe_a', 'probe_b'], $this->tables($registry->connection()));
        self::assertSame(2, $this->scalarCount($registry->connection()->scalar('SELECT COUNT(*) FROM gouveatech_schema_migrations')));
    }

    public function test_history_tables_from_0_1_gain_a_batch_column_and_roll_back_one_legacy_row_at_a_time(): void
    {
        $registry = $this->sqliteRegistry($this->temporaryRoot . DIRECTORY_SEPARATOR . 'legacy.sqlite');
        $directory = $this->migrationDirectory();
        $connection = $registry->connection();
        $this->migration($directory, '20261221000001', 'probe_a');
        $this->migration($directory, '20261221000002', 'probe_b');

        // The 0.1.x history layout, with both migrations applied by the old runner.
        $connection->executeStatement('CREATE TABLE gouveatech_schema_migrations (migration_id VARCHAR(191) NOT NULL PRIMARY KEY, checksum CHAR(64) NOT NULL, applied_at VARCHAR(32) NOT NULL)');
        foreach (['20261221000001_create_probe_a' => 'probe_a', '20261221000002_create_probe_b' => 'probe_b'] as $id => $table) {
            $connection->executeStatement('CREATE TABLE ' . $table . ' (id INTEGER)');
            $checksum = hash_file('sha256', $directory . DIRECTORY_SEPARATOR . $id . '.php');
            $connection->table('gouveatech_schema_migrations')->insert(['migration_id' => $id, 'checksum' => $checksum, 'applied_at' => '2026-12-18T00:00:00Z']);
        }

        $runner = new MigrationRunner($registry, $directory);
        self::assertSame([], $runner->migrate());
        self::assertTrue((new SchemaBuilder($connection))->hasColumn('gouveatech_schema_migrations', 'batch'));

        $this->migration($directory, '20261221000003', 'probe_c');
        self::assertSame(['20261221000003_create_probe_c'], $runner->migrate());
        self::assertSame(['20261221000003_create_probe_c'], $runner->rollbackBatch());
        self::assertSame(['20261221000002_create_probe_b'], $runner->rollbackBatch());
        self::assertSame(['20261221000001_create_probe_a'], $runner->rollbackBatch());
        self::assertSame([], $this->tables($connection));
    }
}
