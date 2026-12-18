<?php

declare(strict_types=1);

use GouveaTech\Core\Application\Application;
use GouveaTech\Core\Application\ApplicationState;
use GouveaTech\Core\Container\Container;
use GouveaTech\Core\Lifecycle\WorkUnitType;
use GouveaTech\DataLayer\Connection;
use GouveaTech\DataLayer\ConnectionConfig;
use GouveaTech\Http\Provider\HttpServiceProvider;
use GouveaTech\Http\Routing\ControllerAction;
use GouveaTech\Http\Routing\Router;
use GouveaTech\Mvc\Provider\MvcServiceProvider;
use GouveaTech\Mvc\View\MvcConfiguration;
use GouveaTech\Persistence\Connection\ConnectionRegistry;
use GouveaTech\Persistence\Examples\Mvc\NotesController;
use GouveaTech\Persistence\Migration\MigrationRunner;
use GouveaTech\Persistence\Provider\PersistenceServiceProvider;
use Psr\Http\Message\ServerRequestFactoryInterface;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

$databasePath = tempnam(sys_get_temp_dir(), 'gt-persistence-mvc-');
if ($databasePath === false) {
    throw new RuntimeException('A temporary SQLite database could not be created.');
}

$application = new Application();
$application->registerProvider(new PersistenceServiceProvider([
    'default' => ConnectionConfig::sqlite($databasePath),
]));
$http = new HttpServiceProvider(
    configureRoutes: static function (Router $router, Container $container): void {
        $container->bind(NotesController::class);
        $router->get('/notes', new ControllerAction(NotesController::class, 'index'));
    },
);
$application->registerProvider($http);
$application->registerProvider(new MvcServiceProvider(
    new MvcConfiguration([dirname(__DIR__) . '/views']),
));

try {
    $application->boot();
    $application->run(WorkUnitType::CLI_COMMAND, static function () use ($application): void {
        $connections = $application->container()->get(ConnectionRegistry::class);
        if (!$connections instanceof ConnectionRegistry) {
            throw new RuntimeException('The persistence provider did not register its scoped connection registry.');
        }
        (new MigrationRunner($connections, dirname(__DIR__, 2) . '/integration/migrations'))->migrate();
        $connections->connection()->transaction(static function (Connection $connection): void {
            $connection->table('notes')->insert(['id' => 1, 'body' => '<trusted output escaped by MVC>']);
        });
    }, 'persistence.mvc.seed');

    $factory = $application->container()->get(ServerRequestFactoryInterface::class);
    if (!$factory instanceof ServerRequestFactoryInterface) {
        throw new RuntimeException('The HTTP provider did not register a PSR-17 server request factory.');
    }
    $response = $http->kernel()->handle($factory->createServerRequest('GET', '/notes'));
    $body = $response->getBody();
    if ($body->isSeekable()) {
        $body->rewind();
    }
    $html = $body->getContents();
    if ($response->getStatusCode() !== 200 || !str_contains($html, '&lt;trusted output escaped by MVC&gt;')) {
        throw new RuntimeException('The MVC persistence request did not return the expected escaped note.');
    }
    echo $html . PHP_EOL;
} finally {
    if ($application->state() === ApplicationState::RUNNING) {
        $application->shutdown();
    }
    if (is_file($databasePath)) {
        unlink($databasePath);
    }
    foreach ([$databasePath . '-journal', $databasePath . '-wal', $databasePath . '-shm'] as $sidecar) {
        if (is_file($sidecar)) {
            unlink($sidecar);
        }
    }
}
