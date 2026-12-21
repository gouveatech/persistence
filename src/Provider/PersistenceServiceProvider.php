<?php

declare(strict_types=1);

namespace GouveaTech\Persistence\Provider;

use GouveaTech\Core\Application\Application;
use GouveaTech\Core\Config\ConfigRepository;
use GouveaTech\Core\Container\Container;
use GouveaTech\Core\Container\Lifetime;
use GouveaTech\Core\Provider\ServiceProvider;
use GouveaTech\DataLayer\ConnectionConfig;
use GouveaTech\Persistence\Connection\ConnectionFactory;
use GouveaTech\Persistence\Connection\ConnectionRegistry;
use GouveaTech\Persistence\Exception\PersistenceException;
use GouveaTech\Persistence\Transaction\TransactionManager;

/** Registers lazy DataLayer connection services with Core. */
final class PersistenceServiceProvider implements ServiceProvider
{
    private readonly ConnectionFactory $factory;

    /**
     * @param array<string, ConnectionConfig> $connections Named, trusted connection configuration.
     */
    public function __construct(array $connections, string $defaultConnection = 'default')
    {
        $this->factory = new ConnectionFactory($connections, $defaultConnection);
    }

    public function id(): string
    {
        return 'gouveatech.persistence';
    }

    /** @return list<string> */
    public function dependencies(): array
    {
        return [];
    }

    public function register(Container $container, ConfigRepository $configuration): void
    {
        foreach ([ConnectionFactory::class, ConnectionRegistry::class, TransactionManager::class] as $id) {
            if ($container->has($id)) {
                throw new PersistenceException("The Core container already has an entry for '{$id}'.");
            }
        }

        $container->instance(ConnectionFactory::class, $this->factory);
        $container->factory(
            ConnectionRegistry::class,
            static function (Container $container): ConnectionRegistry {
                $factory = $container->get(ConnectionFactory::class);
                if (!$factory instanceof ConnectionFactory) {
                    throw new PersistenceException('The configured DataLayer connection factory is unavailable.');
                }

                return new ConnectionRegistry($factory);
            },
            Lifetime::SCOPED,
        );
        $container->factory(
            TransactionManager::class,
            static function (Container $container): TransactionManager {
                $registry = $container->get(ConnectionRegistry::class);
                if (!$registry instanceof ConnectionRegistry) {
                    throw new PersistenceException('The scoped connection registry is unavailable.');
                }

                return $registry->transactions();
            },
            Lifetime::SCOPED,
        );
    }

    public function boot(Application $application): void
    {
    }

    public function shutdown(Application $application): void
    {
    }
}
