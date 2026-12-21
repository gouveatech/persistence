<?php

declare(strict_types=1);

namespace GouveaTech\Persistence\Transaction;

use GouveaTech\DataLayer\Connection;
use GouveaTech\Persistence\Exception\AfterCommitException;
use GouveaTech\Persistence\Exception\PersistenceException;
use GouveaTech\Persistence\Exception\TransactionRollbackException;
use GouveaTech\Persistence\Exception\TransactionStateException;
use PDOException;
use Throwable;

/**
 * Nested transactions for one DataLayer connection: the outermost level is a real transaction, inner levels are
 * savepoints. After-commit callbacks run only once the outermost transaction has committed; callbacks registered
 * inside a level that rolls back are discarded with it.
 *
 * One manager owns one connection for one execution scope (ConnectionRegistry::transactions() provides it).
 * Do not start, commit or roll back the connection directly while the manager is in a transaction.
 */
final class TransactionManager
{
    private const MAX_ATTEMPTS = 10;

    private int $level = 0;

    /** @var list<list<callable(): mixed>> pending callbacks, one list per open level */
    private array $callbacks = [];

    /** Why the transaction can only roll back (a level that could not be undone, or a deadlock), or null. */
    private ?Throwable $rollbackOnly = null;

    public function __construct(private readonly Connection $connection)
    {
    }

    public function connection(): Connection
    {
        return $this->connection;
    }

    /** 0 outside a transaction, 1 in the outermost transaction, 2+ inside savepoints. */
    public function level(): int
    {
        return $this->level;
    }

    public function inTransaction(): bool
    {
        return $this->level > 0;
    }

    /**
     * Run `$operation` atomically and return its result. Inside an active transaction it runs in a savepoint:
     * a failure undoes only this level and the exception propagates. `$attempts` > 1 retries the outermost
     * transaction after a deadlock or serialization failure (SQLSTATE 40001 / 40P01); each attempt starts over
     * and discards the callbacks of the failed attempt, so keep side effects in afterCommit().
     *
     * @template TResult
     * @param callable(Connection): TResult $operation
     * @return TResult
     */
    public function transaction(callable $operation, int $attempts = 1): mixed
    {
        if ($attempts < 1 || $attempts > self::MAX_ATTEMPTS) {
            throw new PersistenceException('Transaction attempts must be between 1 and ' . self::MAX_ATTEMPTS . '.');
        }

        if ($this->level > 0) {
            if ($attempts !== 1) {
                throw new TransactionStateException('Only the outermost transaction can be retried.');
            }

            return $this->savepoint($operation);
        }

        for ($attempt = 1; ; $attempt++) {
            try {
                return $this->outermost($operation);
            } catch (AfterCommitException $committed) {
                throw $committed;
            } catch (Throwable $failure) {
                if ($attempt >= $attempts || !self::isRetryable($failure)) {
                    throw $failure;
                }
                usleep(random_int(2_000, 10_000) * $attempt);
            }
        }
    }

    /**
     * Run `$callback` after the outermost transaction commits, or now when no transaction is open. A callback
     * registered in a savepoint that rolls back, or in a transaction that rolls back, never runs.
     *
     * @param callable(): mixed $callback
     */
    public function afterCommit(callable $callback): void
    {
        if ($this->level === 0) {
            if ($this->connection->inTransaction()) {
                throw new TransactionStateException('A transaction not started by this manager is open; its commit cannot be observed.');
            }
            $callback();

            return;
        }

        $this->callbacks[$this->level - 1][] = $callback;
    }

    /**
     * Roll back an open transaction and drop its callbacks; used when a scope ends with a transaction still open.
     * Errors are swallowed because the connection is being discarded.
     */
    public function abandon(): void
    {
        if ($this->level > 0 && $this->connection->inTransaction()) {
            try {
                $this->connection->rollBack();
            } catch (Throwable) {
                // The connection is being discarded; the server rolls back when it closes.
            }
        }
        $this->reset();
    }

    /**
     * @template TResult
     * @param callable(Connection): TResult $operation
     * @return TResult
     */
    private function outermost(callable $operation): mixed
    {
        if ($this->connection->inTransaction()) {
            throw new TransactionStateException('A transaction not started by this manager is already open on this connection.');
        }

        $this->connection->beginTransaction();
        $this->level = 1;
        $this->callbacks = [[]];
        $this->rollbackOnly = null;

        try {
            $result = $operation($this->connection);
        } catch (Throwable $failure) {
            $this->rollBackOutermost($failure);

            throw $failure;
        }

        $cause = $this->rollbackOnlyCause();
        if ($cause !== null) {
            // The cause stays in the chain, so a deadlock behind it still makes the transaction retryable.
            $failure = new TransactionStateException('A nested transaction failed in a way that requires the whole transaction to roll back.', 0, $cause);
            $this->rollBackOutermost($failure);

            throw $failure;
        }

        if (!$this->connection->inTransaction()) {
            $this->reset();

            throw new TransactionStateException('The transaction was committed or rolled back outside the manager; callbacks were discarded.');
        }

        try {
            $this->connection->commit();
        } catch (Throwable $failure) {
            $this->rollBackOutermost($failure);

            throw $failure;
        }

        $callbacks = $this->pendingCallbacks();
        $this->reset();

        $failures = [];
        foreach ($callbacks as $callback) {
            try {
                $callback();
            } catch (Throwable $callbackFailure) {
                $failures[] = $callbackFailure;
            }
        }
        if ($failures !== []) {
            throw new AfterCommitException($result, $failures);
        }

        return $result;
    }

    /**
     * @template TResult
     * @param callable(Connection): TResult $operation
     * @return TResult
     */
    private function savepoint(callable $operation): mixed
    {
        if ($this->rollbackOnly !== null) {
            throw new TransactionStateException('The transaction is rollback-only because a nested transaction failed.', 0, $this->rollbackOnly);
        }

        $name = $this->connection->quoteIdentifier('gt_savepoint_' . $this->level);
        $this->connection->executeStatement('SAVEPOINT ' . $name);
        $this->level++;
        $this->callbacks[] = [];

        try {
            $result = $operation($this->connection);
        } catch (Throwable $failure) {
            $this->closeLevel();
            try {
                $this->connection->executeStatement('ROLLBACK TO SAVEPOINT ' . $name);
            } catch (Throwable $rollbackFailure) {
                $this->rollbackOnly = new TransactionRollbackException(
                    'A nested transaction failed and its savepoint could not be restored; the outer transaction will be rolled back.',
                    $failure,
                    $rollbackFailure,
                );

                throw $this->rollbackOnly;
            }
            if (self::isRetryable($failure)) {
                // A deadlock may already have rolled the whole transaction back on the server (MySQL does).
                $this->rollbackOnly = $failure;
            }

            throw $failure;
        }

        $cause = $this->rollbackOnlyCause();
        if ($cause !== null) {
            $this->closeLevel();

            throw new TransactionStateException('A deeper nested transaction failed; the outer transaction will be rolled back.', 0, $cause);
        }

        try {
            $this->connection->executeStatement('RELEASE SAVEPOINT ' . $name);
        } catch (Throwable $releaseFailure) {
            $this->closeLevel();
            $this->rollbackOnly = $releaseFailure;

            throw $releaseFailure;
        }

        $committed = $this->closeLevel();
        foreach ($committed as $callback) {
            $this->callbacks[$this->level - 1][] = $callback;
        }

        return $result;
    }

    /**
     * Leave the current level and return its callbacks.
     *
     * @return list<callable(): mixed>
     */
    private function closeLevel(): array
    {
        $callbacks = array_pop($this->callbacks) ?? [];
        $this->level--;

        return $callbacks;
    }

    private function rollBackOutermost(Throwable $failure): void
    {
        $this->reset();
        if (!$this->connection->inTransaction()) {
            return;
        }

        try {
            $this->connection->rollBack();
        } catch (Throwable $rollbackFailure) {
            throw new TransactionRollbackException('The transaction failed and its rollback also failed.', $failure, $rollbackFailure);
        }
    }

    /** Read through a method: the operation may change the state re-entrantly through nested transactions. */
    private function rollbackOnlyCause(): ?Throwable
    {
        return $this->rollbackOnly;
    }

    /** @return list<callable(): mixed> callbacks of the outermost level */
    private function pendingCallbacks(): array
    {
        return $this->callbacks[0] ?? [];
    }

    private function reset(): void
    {
        $this->level = 0;
        $this->callbacks = [];
        $this->rollbackOnly = null;
    }

    /** Deadlocks and serialization failures, recognised by SQLSTATE anywhere in the exception chain. */
    public static function isRetryable(Throwable $failure): bool
    {
        for ($current = $failure; $current !== null; $current = $current->getPrevious()) {
            if ($current instanceof TransactionRollbackException && self::isRetryable($current->rollbackFailure)) {
                return true;
            }
            if (!$current instanceof PDOException) {
                continue;
            }
            $state = $current->errorInfo[0] ?? $current->getCode();
            if ($state === '40001' || $state === '40P01') {
                return true;
            }
        }

        return false;
    }
}
