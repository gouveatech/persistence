<?php

declare(strict_types=1);

namespace GouveaTech\Persistence\Connection;

use GouveaTech\DataLayer\Connection;
use GouveaTech\DataLayer\ConnectionConfig;
use GouveaTech\Persistence\Exception\InvalidConnectionConfigurationException;
use GouveaTech\Persistence\Exception\UnknownConnectionException;

/** Creates DataLayer connections from reviewed, application-owned configuration. */
final class ConnectionFactory
{
    /** @var array<string, ConnectionConfig> */
    private readonly array $configurations;

    /** @param array<array-key, mixed> $configurations */
    public function __construct(
        array $configurations,
        private readonly string $defaultConnection = 'default',
    ) {
        if ($configurations === []) {
            throw new InvalidConnectionConfigurationException('At least one database connection must be configured.');
        }

        $validated = [];
        foreach ($configurations as $name => $configuration) {
            if (!is_string($name) || preg_match('/\A[a-z][a-z0-9_.-]{0,63}\z/D', $name) !== 1) {
                throw new InvalidConnectionConfigurationException('Connection names must be lowercase identifiers.');
            }
            if (!$configuration instanceof ConnectionConfig) {
                throw new InvalidConnectionConfigurationException('Each connection must use a DataLayer ConnectionConfig.');
            }
            if (!in_array($configuration->driver(), ['mysql', 'pgsql', 'sqlite'], true)) {
                throw new InvalidConnectionConfigurationException('Only MySQL, PostgreSQL and SQLite connections are supported.');
            }
            $validated[$name] = $configuration;
        }

        if (!array_key_exists($defaultConnection, $validated)) {
            throw new InvalidConnectionConfigurationException('The default connection must exist in the connection map.');
        }

        $this->configurations = $validated;
    }

    public function connect(?string $name = null): Connection
    {
        $name ??= $this->defaultConnection;
        $configuration = $this->configurations[$name] ?? null;
        if ($configuration === null) {
            throw new UnknownConnectionException('The requested database connection is not configured.');
        }

        return Connection::connect($configuration);
    }

    public function driver(?string $name = null): string
    {
        $name ??= $this->defaultConnection;
        $configuration = $this->configurations[$name] ?? null;
        if ($configuration === null) {
            throw new UnknownConnectionException('The requested database connection is not configured.');
        }

        return $configuration->driver();
    }

    public function has(string $name): bool
    {
        return array_key_exists($name, $this->configurations);
    }

    public function defaultConnectionName(): string
    {
        return $this->defaultConnection;
    }
}
