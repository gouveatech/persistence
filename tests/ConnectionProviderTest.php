<?php

declare(strict_types=1);

namespace GouveaTech\Persistence\Tests;

use GouveaTech\Core\Application\Application;
use GouveaTech\Core\Application\ApplicationState;
use GouveaTech\Core\Lifecycle\WorkUnitType;
use GouveaTech\DataLayer\ConnectionConfig;
use GouveaTech\DataLayer\Exception\ConnectionException;
use GouveaTech\Persistence\Connection\ConnectionFactory;
use GouveaTech\Persistence\Connection\ConnectionRegistry;
use GouveaTech\Persistence\Exception\ConnectionRegistryClosedException;
use GouveaTech\Persistence\Exception\InvalidConnectionConfigurationException;
use GouveaTech\Persistence\Provider\PersistenceServiceProvider;
use GouveaTech\Persistence\Tests\Support\PersistenceTestCase;

final class ConnectionProviderTest extends PersistenceTestCase
{
    public function test_provider_defers_connection_until_requested_and_never_exposes_credentials_in_errors(): void
    {
        $application = new Application();
        $application->registerProvider(new PersistenceServiceProvider([
            'default' => new ConnectionConfig(
                'mysql:host=127.0.0.1;port=1;dbname=secret_database',
                'secret_user',
                'secret_password',
                [\PDO::ATTR_TIMEOUT => 1],
            ),
        ]));

        try {
            $application->boot();
            self::assertSame(ApplicationState::RUNNING, $application->state());
            self::assertInstanceOf(ConnectionFactory::class, $application->container()->get(ConnectionFactory::class));

            $registry = null;
            try {
                $application->run(WorkUnitType::CLI_COMMAND, function () use ($application, &$registry): void {
                    $registry = $application->container()->get(ConnectionRegistry::class);
                    self::assertInstanceOf(ConnectionRegistry::class, $registry);
                    self::assertSame($registry, $application->container()->get(ConnectionRegistry::class));

                    try {
                        $registry->connection();
                        self::fail('The unreachable MySQL connection unexpectedly opened.');
                    } catch (ConnectionException $failure) {
                        self::assertSame('Unable to connect to the database.', $failure->getMessage());
                        self::assertStringNotContainsString('secret_database', $failure->getMessage());
                        self::assertStringNotContainsString('secret_user', $failure->getMessage());
                        self::assertStringNotContainsString('secret_password', $failure->getMessage());
                    }
                });
            } finally {
                if ($registry instanceof ConnectionRegistry) {
                    try {
                        $registry->connection();
                        self::fail('A scoped registry remained usable after the work unit ended.');
                    } catch (ConnectionRegistryClosedException) {
                    }
                }
            }
        } finally {
            if ($application->state() === ApplicationState::RUNNING) {
                $application->shutdown();
            }
        }
    }

    public function test_each_core_work_unit_gets_a_separate_sqlite_connection(): void
    {
        $application = new Application();
        $application->registerProvider(new PersistenceServiceProvider([
            'default' => ConnectionConfig::sqlite(':memory:'),
        ]));
        $firstRegistry = null;
        $secondRegistry = null;
        $firstConnection = null;
        $secondConnection = null;
        $secondScopeTables = [];

        try {
            $application->boot();
            $application->run(WorkUnitType::HTTP_REQUEST, function () use ($application, &$firstRegistry, &$firstConnection): void {
                $firstRegistry = $application->container()->get(ConnectionRegistry::class);
                self::assertInstanceOf(ConnectionRegistry::class, $firstRegistry);
                $firstConnection = $firstRegistry->connection();
                $firstConnection->executeStatement('CREATE TABLE scope_probe (id INTEGER PRIMARY KEY)');
            });
            $application->run(WorkUnitType::HTTP_REQUEST, function () use ($application, &$secondRegistry, &$secondConnection, &$secondScopeTables): void {
                $secondRegistry = $application->container()->get(ConnectionRegistry::class);
                self::assertInstanceOf(ConnectionRegistry::class, $secondRegistry);
                $secondConnection = $secondRegistry->connection();
                $secondScopeTables = $secondConnection->select(
                    "SELECT name FROM sqlite_master WHERE type = 'table' AND name = :name",
                    ['name' => 'scope_probe'],
                );
            });
        } finally {
            if ($application->state() === ApplicationState::RUNNING) {
                $application->shutdown();
            }
        }

        self::assertInstanceOf(ConnectionRegistry::class, $firstRegistry);
        self::assertInstanceOf(ConnectionRegistry::class, $secondRegistry);
        self::assertNotSame($firstRegistry, $secondRegistry);
        self::assertNotSame($firstConnection, $secondConnection);
        self::assertSame([], $secondScopeTables);
        try {
            $secondRegistry->connection();
            self::fail('The second scoped registry remained usable after its work unit ended.');
        } catch (ConnectionRegistryClosedException) {
        }
    }

    public function test_factory_rejects_unsupported_database_drivers(): void
    {
        $this->expectException(InvalidConnectionConfigurationException::class);
        new ConnectionFactory([
            'default' => new ConnectionConfig('sqlsrv:Server=localhost;Database=unused'),
        ]);
    }
}
