<?php

declare(strict_types=1);

namespace GouveaTech\Persistence\Tests;

use GouveaTech\DataLayer\ConnectionConfig;
use GouveaTech\DataLayer\Connection;
use GouveaTech\Persistence\Connection\ConnectionFactory;
use GouveaTech\Persistence\Connection\ConnectionRegistry;
use GouveaTech\Persistence\Exception\MigrationExecutionException;
use GouveaTech\Persistence\Exception\MigrationLockException;
use GouveaTech\Persistence\Migration\MigrationRunner;
use GouveaTech\Persistence\Tests\Support\PersistenceTestCase;
use RuntimeException;
use Throwable;

final class MySqlMigrationTest extends PersistenceTestCase
{
    private ?ConnectionFactory $factory = null;

    private ?ConnectionRegistry $registry = null;

    /** @var list<string> */
    private array $tables = [];

    protected function setUp(): void
    {
        parent::setUp();
        $dsn = getenv('GT_PERSISTENCE_MYSQL_DSN');
        if (!is_string($dsn) || trim($dsn) === '') {
            if (getenv('GT_PERSISTENCE_REQUIRE_MYSQL') === '1') {
                throw new RuntimeException('The MySQL integration job requires a configured test DSN.');
            }
            self::markTestSkipped('A dedicated MySQL test DSN was not configured.');
        }
        if (preg_match('/(?:^|;)dbname=[A-Za-z0-9_]*_test(?:;|$)/', $dsn) !== 1) {
            throw new RuntimeException('The MySQL test DSN must select a database ending in _test.');
        }

        $username = getenv('GT_PERSISTENCE_MYSQL_USER');
        $password = getenv('GT_PERSISTENCE_MYSQL_PASSWORD');
        $this->factory = new ConnectionFactory([
            'default' => new ConnectionConfig(
                $dsn,
                is_string($username) && $username !== '' ? $username : null,
                is_string($password) ? $password : null,
            ),
        ]);
        $this->registry = new ConnectionRegistry($this->factory);
        $connection = $this->registry->connection();
        $connection->executeStatement('DROP TABLE IF EXISTS ' . $connection->quoteIdentifier('gouveatech_schema_migrations'));
    }

    protected function tearDown(): void
    {
        if ($this->registry !== null) {
            try {
                $connection = $this->registry->connection();
                foreach ($this->tables as $table) {
                    $connection->executeStatement('DROP TABLE IF EXISTS ' . $connection->quoteIdentifier($table));
                }
                $connection->executeStatement('DROP TABLE IF EXISTS ' . $connection->quoteIdentifier('gouveatech_schema_migrations'));
            } catch (Throwable) {
                // The CI database is disposable; cleanup must not mask a migration assertion.
            }
            $this->registry->close();
        }
        parent::tearDown();
    }

    public function test_mysql_migrations_are_idempotent_and_can_be_rolled_back(): void
    {
        $table = 'gt_persist_' . bin2hex(random_bytes(4));
        $this->tables[] = $table;
        $directory = $this->migrationDirectory();
        $this->writeMigration(
            $directory,
            '20261218000101',
            'create_mysql_probe',
            ['CREATE TABLE ' . $this->quote($table) . ' (id INTEGER PRIMARY KEY, label VARCHAR(32) NOT NULL)'],
            ['DROP TABLE IF EXISTS ' . $this->quote($table)],
        );
        $runner = new MigrationRunner($this->requiredRegistry(), $directory);

        self::assertSame(['20261218000101_create_mysql_probe'], $runner->migrate());
        self::assertSame([], $runner->migrate());
        self::assertSame('20261218000101_create_mysql_probe', $runner->rollbackLast());
        self::assertSame(0, $this->tableCount($table));
    }

    public function test_mysql_unicode_collation_rolls_back_highest_php_ordered_version(): void
    {
        $connection = $this->requiredRegistry()->connection();
        $history = $connection->quoteIdentifier('gouveatech_schema_migrations');
        $events = 'gt_persist_rollback_order_' . bin2hex(random_bytes(4));
        $quotedEvents = $connection->quoteIdentifier($events);
        $this->tables[] = $events;

        $connection->executeStatement(
            'CREATE TABLE ' . $history . ' ('
            . 'migration_id VARCHAR(191) NOT NULL PRIMARY KEY, '
            . 'checksum CHAR(64) NOT NULL, '
            . 'applied_at VARCHAR(32) NOT NULL'
            . ') CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci',
        );
        $connection->executeStatement(
            'CREATE TABLE ' . $quotedEvents . ' ('
            . 'migration_id VARCHAR(191) NOT NULL PRIMARY KEY'
            . ') CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci',
        );

        $firstId = '20261218060101_a1';
        $secondId = '20261218060101_a_';
        $directory = $this->migrationDirectory();
        $this->writeMigration(
            $directory,
            '20261218060101',
            'a1',
            ['INSERT INTO ' . $quotedEvents . ' (migration_id) VALUES (' . var_export($firstId, true) . ')'],
            ['DELETE FROM ' . $quotedEvents . ' WHERE migration_id = ' . var_export($firstId, true)],
        );
        $this->writeMigration(
            $directory,
            '20261218060101',
            'a_',
            ['INSERT INTO ' . $quotedEvents . ' (migration_id) VALUES (' . var_export($secondId, true) . ')'],
            ['DELETE FROM ' . $quotedEvents . ' WHERE migration_id = ' . var_export($secondId, true)],
        );
        $runner = new MigrationRunner($this->requiredRegistry(), $directory);

        self::assertSame([$firstId, $secondId], $runner->migrate());
        self::assertSame(
            [$secondId, $firstId],
            array_column($connection->select('SELECT migration_id FROM ' . $history . ' ORDER BY migration_id'), 'migration_id'),
            'utf8mb4_unicode_ci must return the order that exposed the original rollback defect.',
        );
        self::assertSame($secondId, $runner->rollbackLast());
        self::assertSame(
            [$firstId],
            array_column($connection->select('SELECT migration_id FROM ' . $quotedEvents . ' ORDER BY migration_id'), 'migration_id'),
        );
        self::assertSame(
            [$firstId],
            array_column($connection->select('SELECT migration_id FROM ' . $history . ' ORDER BY migration_id'), 'migration_id'),
        );
    }

    public function test_mysql_advisory_lock_rejects_a_second_migration_runner(): void
    {
        $table = 'gt_persist_lock_' . bin2hex(random_bytes(4));
        $this->tables[] = $table;
        $directory = $this->migrationDirectory();
        $this->writeMigration(
            $directory,
            '20261218000102',
            'create_lock_probe',
            ['CREATE TABLE ' . $this->quote($table) . ' (id INTEGER PRIMARY KEY)'],
            ['DROP TABLE IF EXISTS ' . $this->quote($table)],
        );
        $holder = $this->requiredRegistry()->connection();
        $lockName = 'gouveatech.persistence.schema-migrations.v1';
        $acquired = $holder->scalar(
            'SELECT GET_LOCK(:lock_name, :timeout_seconds)',
            ['lock_name' => $lockName, 'timeout_seconds' => 0],
        );
        self::assertContains($acquired, [1, '1']);

        $secondRegistry = new ConnectionRegistry($this->requiredFactory());
        try {
            $runner = new MigrationRunner($secondRegistry, $directory, lockTimeoutSeconds: 0);
            $this->expectException(MigrationLockException::class);
            $runner->migrate();
        } finally {
            $holder->scalar('SELECT RELEASE_LOCK(:lock_name)', ['lock_name' => $lockName]);
            $secondRegistry->close();
        }
    }

    public function test_mysql_ddl_failure_is_reported_without_claiming_atomic_rollback(): void
    {
        $table = 'gt_persist_partial_' . bin2hex(random_bytes(4));
        $this->tables[] = $table;
        $directory = $this->migrationDirectory();
        $this->writeMigration(
            $directory,
            '20261218000103',
            'create_then_fail',
            ['CREATE TABLE ' . $this->quote($table) . ' (id INTEGER PRIMARY KEY)'],
            ['DROP TABLE IF EXISTS ' . $this->quote($table)],
            true,
        );
        $runner = new MigrationRunner($this->requiredRegistry(), $directory);

        try {
            $runner->migrate();
            self::fail('The synthetic MySQL migration failure was not propagated.');
        } catch (MigrationExecutionException $failure) {
            self::assertSame(
                'Migration \'20261218000103_create_then_fail\' failed. Inspect the database state before retrying.',
                $failure->getMessage(),
            );
        }
        self::assertSame(1, $this->tableCount($table));
        self::assertSame(0, $this->scalarCount(
            $this->requiredRegistry()->connection()->scalar(
                'SELECT COUNT(*) FROM gouveatech_schema_migrations WHERE migration_id = :migration_id',
                ['migration_id' => '20261218000103_create_then_fail'],
            ),
        ));
    }

    public function test_mysql_transaction_rolls_back_new_rows_and_preserves_existing_data(): void
    {
        $table = 'gt_persist_tx_' . bin2hex(random_bytes(4));
        $this->tables[] = $table;
        $connection = $this->requiredRegistry()->connection();
        $quoted = $connection->quoteIdentifier($table);
        $connection->executeStatement(
            'CREATE TABLE ' . $quoted . ' (id INTEGER PRIMARY KEY, label VARCHAR(32) NOT NULL) ENGINE=InnoDB',
        );
        $connection->table($table)->insert(['id' => 1, 'label' => 'preserved']);

        try {
            $connection->transaction(static function (Connection $connection) use ($table): void {
                $connection->table($table)->insert(['id' => 2, 'label' => 'rolled back']);
                throw new RuntimeException('synthetic transaction failure');
            });
        } catch (RuntimeException $failure) {
            self::assertSame('synthetic transaction failure', $failure->getMessage());
        }

        self::assertSame(
            [['label' => 'preserved']],
            $connection->select('SELECT label FROM ' . $quoted . ' ORDER BY id'),
        );
    }

    private function quote(string $identifier): string
    {
        return $this->requiredRegistry()->connection()->quoteIdentifier($identifier);
    }

    private function tableCount(string $table): int
    {
        $count = $this->requiredRegistry()->connection()->scalar(
            'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = :table_name',
            ['table_name' => $table],
        );

        return $this->scalarCount($count);
    }

    private function requiredRegistry(): ConnectionRegistry
    {
        if ($this->registry === null) {
            throw new RuntimeException('MySQL test setup was not completed.');
        }

        return $this->registry;
    }

    private function requiredFactory(): ConnectionFactory
    {
        if ($this->factory === null) {
            throw new RuntimeException('MySQL test setup was not completed.');
        }

        return $this->factory;
    }
}
