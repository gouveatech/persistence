<?php

declare(strict_types=1);

namespace GouveaTech\Persistence\Connection;

use GouveaTech\Core\Container\DisposableInterface;
use GouveaTech\DataLayer\Connection;
use GouveaTech\Persistence\Exception\ConnectionRegistryClosedException;

/** Owns the lazily opened connections for one Core execution scope. */
final class ConnectionRegistry implements DisposableInterface
{
    /** @var array<string, Connection> */
    private array $connections = [];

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

    public function driver(?string $name = null): string
    {
        return $this->factory->driver($name);
    }

    public function hasConfiguredConnection(string $name): bool
    {
        return $this->factory->has($name);
    }

    /** Drop owned references; DataLayer closes its private PDO when no references remain. */
    public function close(): void
    {
        $this->connections = [];
        $this->closed = true;
    }
}
