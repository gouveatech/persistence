<?php

declare(strict_types=1);

namespace GouveaTech\Persistence\Connection;

use GouveaTech\Core\Container\DisposableInterface;
use GouveaTech\DataLayer\Connection;
use GouveaTech\Persistence\Exception\ConnectionRegistryClosedException;
use GouveaTech\Persistence\Transaction\TransactionManager;
use Throwable;

/** Owns the lazily opened connections for one Core execution scope. */
final class ConnectionRegistry implements DisposableInterface
{
    /** @var array<string, Connection> */
    private array $connections = [];

    /** @var array<string, TransactionManager> */
    private array $transactions = [];

    private bool $closed = false;

    public function __construct(private readonly ConnectionFactory $factory)
    {
    }

    public function connection(?string $name = null): Connection
    {
        if ($this->closed) {
            throw new ConnectionRegistryClosedException('The scoped database connection registry has been closed.');
        }

        $name ??= $this->factory->defaultConnectionName();
        if (!isset($this->connections[$name])) {
            $this->connections[$name] = $this->factory->connect($name);
        }

        return $this->connections[$name];
    }

    /**
     * The transaction manager of a connection in this scope: nested transactions with savepoints and
     * after-commit callbacks. It is created with the connection and discarded with the scope.
     */
    public function transactions(?string $name = null): TransactionManager
    {
        $name ??= $this->factory->defaultConnectionName();
        $connection = $this->connection($name);

        return $this->transactions[$name] ??= new TransactionManager($connection);
    }

    public function driver(?string $name = null): string
    {
        return $this->factory->driver($name);
    }

    public function hasConfiguredConnection(string $name): bool
    {
        return $this->factory->has($name);
    }

    /**
     * Roll back any transaction the scope left open, discard pending after-commit callbacks and drop owned
     * references; DataLayer closes its private PDO when no references remain.
     */
    public function close(): void
    {
        foreach ($this->transactions as $manager) {
            $manager->abandon();
        }
        foreach ($this->connections as $connection) {
            try {
                if ($connection->inTransaction()) {
                    $connection->rollBack();
                }
            } catch (Throwable) {
                // The connection is being discarded; the server rolls back when it closes.
            }
        }
        $this->transactions = [];
        $this->connections = [];
        $this->closed = true;
    }
}
