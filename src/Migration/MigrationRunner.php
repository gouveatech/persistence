<?php

declare(strict_types=1);

namespace GouveaTech\Persistence\Migration;

use GouveaTech\DataLayer\Connection;
use GouveaTech\Persistence\Connection\ConnectionRegistry;
use GouveaTech\Persistence\Exception\MigrationChecksumMismatchException;
use GouveaTech\Persistence\Exception\MigrationDiscoveryException;
use GouveaTech\Persistence\Exception\MigrationException;
use GouveaTech\Persistence\Exception\MigrationExecutionException;
use GouveaTech\Persistence\Exception\MigrationLockException;
use GouveaTech\Persistence\Exception\MissingMigrationException;
use GouveaTech\Persistence\Exception\UnknownConnectionException;
use GouveaTech\Persistence\Schema\SchemaInspector;
use Throwable;

/** Executes pending migrations through a scoped DataLayer connection. */
final class MigrationRunner
{
    private const TABLE = 'gouveatech_schema_migrations';
    private const MYSQL_LOCK = 'gouveatech.persistence.schema-migrations.v1';
    /** pg_advisory_lock key: the first 60 bits of SHA-256('gouveatech.persistence.schema-migrations.v1'). */
    private const PGSQL_LOCK_KEY = 0x93a56c8dafa32b7;

    private readonly MigrationDiscoverer $discoverer;

    public function __construct(
        private readonly ConnectionRegistry $connections,
        private readonly string $directory,
        private readonly ?string $connectionName = null,
        private readonly int $lockTimeoutSeconds = 10,
        ?MigrationDiscoverer $discoverer = null,
    ) {
        if ($lockTimeoutSeconds < 0 || $lockTimeoutSeconds > 300) {
            throw new MigrationException('The migration lock timeout must be between 0 and 300 seconds.');
        }

        $this->discoverer = $discoverer ?? new MigrationDiscoverer();
    }

    /**
     * Apply pending migrations in filename order and return the applied migration IDs.
     *
     * @return list<string>
     */
    public function migrate(): array
    {
        $migrations = $this->discoverer->discover($this->directory);
        $connection = $this->connection();

        return $this->withMigrationLock($connection, function () use ($connection, $migrations): array {
            $this->ensureRepository($connection);
            $applied = $this->appliedMigrations($connection);
            $this->validateAppliedMigrations($migrations, $applied);
            $pending = [];
            foreach ($migrations as $migration) {
                if (!array_key_exists($migration->id, $applied)) {
                    $pending[] = $migration;
                }
            }

            $batch = $this->nextBatch($connection);
            $appliedNow = [];
            foreach ($pending as $migration) {
                try {
                    $this->atomically($connection, function () use ($connection, $migration, $batch): void {
                        $migration->migration->up($connection);
                        $this->insertRecord($connection, $migration, $batch);
                    });
                } catch (Throwable $failure) {
                    throw new MigrationExecutionException(
                        "Migration '{$migration->id}' failed. Inspect the database state before retrying.",
                        0,
                        $failure,
                    );
                }
                $appliedNow[] = $migration->id;
            }

            return $appliedNow;
        });
    }

    /** Roll back the highest-version applied migration, or return null when none are applied. */
    public function rollbackLast(): ?string
    {
        $migrations = $this->discoverer->discover($this->directory);
        $connection = $this->connection();

        return $this->withMigrationLock($connection, function () use ($connection, $migrations): ?string {
            $this->ensureRepository($connection);
            $applied = $this->appliedMigrations($connection);
            $this->validateAppliedMigrations($migrations, $applied);
            if ($applied === []) {
                return null;
            }

            $lastId = array_key_last($applied);
            $migration = null;
            foreach ($migrations as $candidate) {
                if ($candidate->id === $lastId) {
                    $migration = $candidate;
                    break;
                }
            }
            if ($migration === null) {
                throw new MissingMigrationException('The latest applied migration is not present in the configured directory.');
            }

            $this->rollBackMigration($connection, $migration);

            return $lastId;
        });
    }

    /**
     * Roll back every migration of the latest batch (one migrate() call), newest version first, and return their
     * IDs. History rows written before batches existed count as one batch each, newest first. Returns an empty
     * list when nothing is applied. On MySQL each down() commits as it runs, so a failure part-way leaves the
     * earlier migrations of the batch rolled back; on PostgreSQL each migration is atomic; on SQLite the whole
     * batch is atomic.
     *
     * @return list<string>
     */
    public function rollbackBatch(): array
    {
        $migrations = $this->discoverer->discover($this->directory);
        $connection = $this->connection();

        return $this->withMigrationLock($connection, function () use ($connection, $migrations): array {
            $this->ensureRepository($connection);
            $applied = $this->appliedMigrations($connection);
            $this->validateAppliedMigrations($migrations, $applied);
            if ($applied === []) {
                return [];
            }

            $ids = $this->latestBatch($connection);
            $known = [];
            foreach ($migrations as $migration) {
                $known[$migration->id] = $migration;
            }

            $rolledBack = [];
            foreach ($ids as $id) {
                $migration = $known[$id] ?? null;
                if ($migration === null) {
                    throw new MissingMigrationException("Applied migration '{$id}' is missing from the configured directory.");
                }
                $this->rollBackMigration($connection, $migration);
                $rolledBack[] = $id;
            }

            return $rolledBack;
        });
    }

    private function rollBackMigration(Connection $connection, DiscoveredMigration $migration): void
    {
        try {
            $this->atomically($connection, function () use ($connection, $migration): void {
                $migration->migration->down($connection);
                $this->deleteRecord($connection, $migration->id);
            });
        } catch (Throwable $failure) {
            throw new MigrationExecutionException(
                "Rollback of migration '{$migration->id}' failed. Inspect the database state before retrying.",
                0,
                $failure,
            );
        }
    }

    /**
     * PostgreSQL runs DDL transactionally, so each migration and its history row commit together. SQLite is
     * already inside the batch transaction that holds the writer lock; MySQL commits DDL implicitly.
     *
     * @param callable(): void $operation
     */
    private function atomically(Connection $connection, callable $operation): void
    {
        if ($this->connections->driver($this->connectionName) !== 'pgsql') {
            $operation();

            return;
        }

        $connection->transaction(static function () use ($operation): void {
            $operation();
        });
    }

    private function connection(): Connection
    {
        try {
            return $this->connections->connection($this->connectionName);
        } catch (UnknownConnectionException $failure) {
            throw new MigrationException('The migration database connection is not configured.', 0, $failure);
        }
    }

    /**
     * @template TResult
     * @param callable(): TResult $operation
     * @return TResult
     */
    private function withMigrationLock(Connection $connection, callable $operation): mixed
    {
        $driver = $this->connections->driver($this->connectionName);
        if ($driver === 'mysql') {
            return $this->withMysqlLock($connection, $operation);
        }
        if ($driver === 'sqlite') {
            return $this->withSqliteLock($connection, $operation);
        }
        if ($driver === 'pgsql') {
            return $this->withPgsqlLock($connection, $operation);
        }

        throw new MigrationLockException('Migrations support only MySQL, PostgreSQL and SQLite connections.');
    }

    /**
     * Session-level advisory lock, polled until the timeout because pg_advisory_lock() would wait forever.
     *
     * @template TResult
     * @param callable(): TResult $operation
     * @return TResult
     */
    private function withPgsqlLock(Connection $connection, callable $operation): mixed
    {
        $deadline = microtime(true) + $this->lockTimeoutSeconds;
        try {
            do {
                $acquired = $connection->scalar('SELECT pg_try_advisory_lock(CAST(? AS BIGINT))', [self::PGSQL_LOCK_KEY]);
                if ($acquired === true) {
                    break;
                }
                if (microtime(true) >= $deadline) {
                    throw new MigrationLockException('The PostgreSQL migration lock is already held or unavailable.');
                }
                usleep(100_000);
            } while (true);
        } catch (MigrationLockException $held) {
            throw $held;
        } catch (Throwable $failure) {
            throw new MigrationLockException('The PostgreSQL migration lock could not be acquired.', 0, $failure);
        }

        try {
            return $operation();
        } finally {
            try {
                $released = $connection->scalar('SELECT pg_advisory_unlock(CAST(? AS BIGINT))', [self::PGSQL_LOCK_KEY]);
            } catch (Throwable $failure) {
                throw new MigrationLockException('The PostgreSQL migration lock could not be released.', 0, $failure);
            }
            if ($released !== true) {
                throw new MigrationLockException('The PostgreSQL migration lock was no longer held by this connection.');
            }
        }
    }

    /**
     * @template TResult
     * @param callable(): TResult $operation
     * @return TResult
     */
    private function withMysqlLock(Connection $connection, callable $operation): mixed
    {
        try {
            $result = $connection->scalar(
                'SELECT GET_LOCK(:lock_name, :timeout_seconds)',
                ['lock_name' => self::MYSQL_LOCK, 'timeout_seconds' => $this->lockTimeoutSeconds],
            );
        } catch (Throwable $failure) {
            throw new MigrationLockException('The MySQL migration lock could not be acquired.', 0, $failure);
        }
        if ($result !== 1 && $result !== '1') {
            throw new MigrationLockException('The MySQL migration lock is already held or unavailable.');
        }

        try {
            return $operation();
        } finally {
            try {
                $released = $connection->scalar('SELECT RELEASE_LOCK(:lock_name)', ['lock_name' => self::MYSQL_LOCK]);
            } catch (Throwable $failure) {
                throw new MigrationLockException('The MySQL migration lock could not be released.', 0, $failure);
            }
            if ($released !== 1 && $released !== '1') {
                throw new MigrationLockException('The MySQL migration lock was no longer held by this connection.');
            }
        }
    }

    /**
     * @template TResult
     * @param callable(): TResult $operation
     * @return TResult
     */
    private function withSqliteLock(Connection $connection, callable $operation): mixed
    {
        try {
            $busyTimeout = $this->lockTimeoutSeconds * 1000;
            $connection->executeStatement('PRAGMA busy_timeout = ' . $busyTimeout);
            $connection->executeStatement('BEGIN IMMEDIATE');
        } catch (Throwable $failure) {
            throw new MigrationLockException('The SQLite migration lock could not be acquired.', 0, $failure);
        }

        try {
            $result = $operation();
            $connection->executeStatement('COMMIT');

            return $result;
        } catch (Throwable $failure) {
            try {
                $connection->executeStatement('ROLLBACK');
            } catch (Throwable) {
                // Preserve the migration or commit failure.
            }

            throw $failure;
        }
    }

    private function ensureRepository(Connection $connection): void
    {
        $table = $connection->quoteIdentifier(self::TABLE);
        try {
            $connection->executeStatement(
                'CREATE TABLE IF NOT EXISTS ' . $table . ' ('
                . 'migration_id VARCHAR(191) NOT NULL PRIMARY KEY, '
                . 'checksum CHAR(64) NOT NULL, '
                . 'applied_at VARCHAR(32) NOT NULL, '
                . 'batch INTEGER NULL'
                . ')',
            );
            // History tables created by 0.1.x have no batch column; their rows keep a NULL batch.
            if (!(new SchemaInspector($connection))->hasColumn(self::TABLE, 'batch')) {
                $connection->executeStatement('ALTER TABLE ' . $table . ' ADD COLUMN batch INTEGER NULL');
            }
        } catch (Throwable $failure) {
            throw new MigrationException('Migration history storage could not be initialized.', 0, $failure);
        }
    }

    private function nextBatch(Connection $connection): int
    {
        $table = $connection->quoteIdentifier(self::TABLE);
        try {
            $current = $connection->scalar('SELECT MAX(batch) FROM ' . $table);
        } catch (Throwable $failure) {
            throw new MigrationException('Migration history could not be read.', 0, $failure);
        }
        if ($current === null) {
            return 1;
        }
        if (is_int($current) && $current >= 0) {
            return $current + 1;
        }
        if (is_string($current) && ctype_digit($current)) {
            return (int) $current + 1;
        }

        throw new MigrationException('Migration history contains an invalid batch number.');
    }

    /**
     * IDs of the latest batch, newest version first. Without batched rows, the newest legacy row alone.
     *
     * @return list<string>
     */
    private function latestBatch(Connection $connection): array
    {
        $table = $connection->quoteIdentifier(self::TABLE);
        try {
            $rows = $connection->select('SELECT migration_id, batch FROM ' . $table);
        } catch (Throwable $failure) {
            throw new MigrationException('Migration history could not be read.', 0, $failure);
        }

        $latest = null;
        $byBatch = [];
        $legacy = [];
        foreach ($rows as $row) {
            $id = $row['migration_id'] ?? null;
            $batch = $row['batch'] ?? null;
            if (!is_string($id)) {
                throw new MigrationException('Migration history contains an invalid record.');
            }
            if ($batch === null) {
                $legacy[] = $id;
                continue;
            }
            if (is_string($batch) && ctype_digit($batch)) {
                $batch = (int) $batch;
            }
            if (!is_int($batch) || $batch < 1) {
                throw new MigrationException('Migration history contains an invalid batch number.');
            }
            $byBatch[$batch][] = $id;
            $latest = $latest === null ? $batch : max($latest, $batch);
        }

        $ids = $latest === null ? $legacy : $byBatch[$latest];
        usort($ids, static fn (string $left, string $right): int => strcmp($right, $left));

        return $latest === null ? array_slice($ids, 0, 1) : $ids;
    }

    /**
     * @return array<string, string> ID to SHA-256 checksum, sorted by migration ID.
     */
    private function appliedMigrations(Connection $connection): array
    {
        $table = $connection->quoteIdentifier(self::TABLE);
        try {
            $rows = $connection->select('SELECT migration_id, checksum FROM ' . $table . ' ORDER BY migration_id');
        } catch (Throwable $failure) {
            throw new MigrationException('Migration history could not be read.', 0, $failure);
        }

        $applied = [];
        foreach ($rows as $row) {
            $id = $row['migration_id'] ?? null;
            $checksum = $row['checksum'] ?? null;
            if (!is_string($id) || !is_string($checksum) || preg_match('/\A[a-f0-9]{64}\z/D', $checksum) !== 1) {
                throw new MigrationException('Migration history contains an invalid record.');
            }
            if (array_key_exists($id, $applied)) {
                throw new MigrationException('Migration history contains a duplicate record.');
            }
            $applied[$id] = $checksum;
        }

        ksort($applied, SORT_STRING);

        return $applied;
    }

    /**
     * @param list<DiscoveredMigration> $migrations
     * @param array<string, string> $applied
     */
    private function validateAppliedMigrations(array $migrations, array $applied): void
    {
        $known = [];
        foreach ($migrations as $migration) {
            $known[$migration->id] = $migration;
        }
        foreach ($applied as $id => $checksum) {
            $migration = $known[$id] ?? null;
            if ($migration === null) {
                throw new MissingMigrationException("Applied migration '{$id}' is missing from the configured directory.");
            }
            if (!hash_equals($migration->checksum, $checksum)) {
                throw new MigrationChecksumMismatchException("Applied migration '{$id}' has changed since it was recorded.");
            }
        }
    }

    private function insertRecord(Connection $connection, DiscoveredMigration $migration, int $batch): void
    {
        $table = $connection->quoteIdentifier(self::TABLE);
        $connection->executeStatement(
            'INSERT INTO ' . $table . ' (migration_id, checksum, applied_at, batch) '
            . 'VALUES (:migration_id, :checksum, :applied_at, :batch)',
            [
                'migration_id' => $migration->id,
                'checksum' => $migration->checksum,
                'applied_at' => gmdate('Y-m-d\TH:i:s\Z'),
                'batch' => $batch,
            ],
        );
    }

    private function deleteRecord(Connection $connection, string $id): void
    {
        $table = $connection->quoteIdentifier(self::TABLE);
        $connection->executeStatement(
            'DELETE FROM ' . $table . ' WHERE migration_id = :migration_id',
            ['migration_id' => $id],
        );
    }
}
