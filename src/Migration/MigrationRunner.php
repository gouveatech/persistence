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
use Throwable;

/** Executes pending migrations through a scoped DataLayer connection. */
final class MigrationRunner
{
    private const TABLE = 'gouveatech_schema_migrations';
    private const MYSQL_LOCK = 'gouveatech.persistence.schema-migrations.v1';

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

            $appliedNow = [];
            foreach ($pending as $migration) {
                try {
                    $migration->migration->up($connection);
                    $this->insertRecord($connection, $migration);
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

            try {
                $migration->migration->down($connection);
                $this->deleteRecord($connection, $lastId);
            } catch (Throwable $failure) {
                throw new MigrationExecutionException(
                    "Rollback of migration '{$lastId}' failed. Inspect the database state before retrying.",
                    0,
                    $failure,
                );
            }

            return $lastId;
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

        throw new MigrationLockException('Migrations support only MySQL and SQLite connections.');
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
                . 'applied_at VARCHAR(32) NOT NULL'
                . ')',
            );
        } catch (Throwable $failure) {
            throw new MigrationException('Migration history storage could not be initialized.', 0, $failure);
        }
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

    private function insertRecord(Connection $connection, DiscoveredMigration $migration): void
    {
        $table = $connection->quoteIdentifier(self::TABLE);
        $connection->executeStatement(
            'INSERT INTO ' . $table . ' (migration_id, checksum, applied_at) '
            . 'VALUES (:migration_id, :checksum, :applied_at)',
            [
                'migration_id' => $migration->id,
                'checksum' => $migration->checksum,
                'applied_at' => gmdate('Y-m-d\TH:i:s\Z'),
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
