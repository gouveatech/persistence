# GouveaTech Persistence

Persistence integration and database migration tools for the GouveaTech PHP Framework, built on the GouveaTech DataLayer.

This repository contains the first implementation candidate. No stable Persistence version has been published; the candidate is awaiting independent review.

## Requirements

- PHP 8.1 through 8.5.
- Composer 2.
- GouveaTech Core 0.1.x.
- GouveaTech DataLayer 0.1.x.
- PDO and the driver for the selected database.
- MySQL is the primary supported database. SQLite is supported for tests and compatible application workloads.
- MIT license.

The currently published DataLayer 0.1.0 tag is marked as a GitHub prerelease. This candidate targets its public API and records that dependency state for independent review.

## Installation

There is no stable Packagist version yet. After a reviewed stable tag is published, install it with Composer:

~~~sh
composer require gouveatech/persistence:^0.1
~~~

To work on this candidate, clone the GitHub repository and run Composer from its root:

~~~sh
composer install
composer quickstart
~~~

The Quick Start uses an in-memory SQLite database and synthetic data.

## Quick Start

The executable example boots Core, registers the Persistence provider, runs a versioned migration, performs CRUD through DataLayer, commits a transaction, and handles a database error without printing driver diagnostics:

~~~sh
composer quickstart
~~~

The example source is in examples/integration/bin/demo.php. A separate request example demonstrates a scoped DataLayer connection through the public HTTP and MVC providers:

~~~sh
composer demo:mvc
~~~

That example creates a temporary SQLite file, makes an MVC request, checks HTML escaping, and removes the temporary database.

## Connections

Persistence does not create a connection during provider registration or application boot. It accepts named DataLayer ConnectionConfig objects and opens each connection only when requested:

~~~php
use GouveaTech\Core\Application\Application;
use GouveaTech\Core\Lifecycle\WorkUnitType;
use GouveaTech\DataLayer\ConnectionConfig;
use GouveaTech\Persistence\Connection\ConnectionRegistry;
use GouveaTech\Persistence\Provider\PersistenceServiceProvider;

$host = getenv('DB_HOST');
$database = getenv('DB_NAME');
$username = getenv('DB_USER');
$password = getenv('DB_PASSWORD');

if (!is_string($host) || $host === '' || !is_string($database) || $database === '') {
    throw new RuntimeException('Database host and name must be configured.');
}

$application = new Application();
$application->registerProvider(new PersistenceServiceProvider([
    'default' => ConnectionConfig::mysql(
        host: $host,
        database: $database,
        username: is_string($username) && $username !== '' ? $username : null,
        password: is_string($password) ? $password : null,
    ),
]));
$application->boot();

try {
    $application->run(WorkUnitType::HTTP_REQUEST, static function () use ($application): void {
        $connections = $application->container()->get(ConnectionRegistry::class);
        $users = $connections->connection()->table('users')->where('active', '=', true)->get();
        // Use $users in this request; do not retain the scoped connection in shared state.
    });
} finally {
    $application->shutdown();
}
~~~

Keep credentials in environment configuration or a secrets manager. Do not put passwords or credential-bearing DSNs in source control, logs, issue reports, or public exception responses.

ConnectionRegistry is scoped to the current Core work unit. It caches one lazy DataLayer Connection per configured name within that unit and releases its owned references when the scope closes. Core scopes do not authenticate, authorize, or isolate tenant data. DataLayer Connection has no explicit close method; callers must not retain a connection beyond its scope.

You can configure multiple connections and select a default:

~~~php
$provider = new PersistenceServiceProvider(
    connections: [
        'primary' => ConnectionConfig::mysql($host, $database, $username, $password),
        'scratch' => ConnectionConfig::sqlite(':memory:'),
    ],
    defaultConnection: 'primary',
);
~~~

## Data access and transactions

The package does not implement another PDO wrapper or query builder. It returns DataLayer Connection instances:

~~~php
$connection->table('orders')
    ->where('company_id', '=', $companyId)
    ->where('status', '=', 'open')
    ->orderBy('id')
    ->get();

$connection->transaction(static function (Connection $connection): void {
    $connection->table('accounts')->where('id', '=', 1)->update(['balance' => 90]);
    $connection->table('ledger')->insert(['account_id' => 1, 'amount' => -10]);
});
~~~

Use prepared parameters for raw SQL values. SQL identifiers cannot be bound as parameters. DataLayer requires explicit conditions for update and delete and does not provide joins, ORM models, schema builders, or automatic tenant predicates.

DataLayer transactions do not support nesting or savepoints. Do not call manual commit or rollback from inside its transaction callback.

## Migrations

Migration files are trusted PHP code named with a UTC timestamp and a lowercase description, for example 20261218000100_create_notes.php. Each file must return a MigrationInterface instance with up() and down() methods.

~~~php
return new class implements MigrationInterface {
    public function up(Connection $connection): void
    {
        $connection->executeStatement(
            'CREATE TABLE notes (id INTEGER PRIMARY KEY, body VARCHAR(255) NOT NULL)',
        );
    }

    public function down(Connection $connection): void
    {
        $connection->executeStatement('DROP TABLE IF EXISTS notes');
    }
};
~~~

Run migrations explicitly from a CLI command or a deployment task, not automatically from an HTTP request:

~~~php
$runner = new MigrationRunner($connections, __DIR__ . '/database/migrations');
$appliedIds = $runner->migrate();
$rolledBackId = $runner->rollbackLast();
~~~

The runner sorts versions deterministically, stores each applied ID and SHA-256 checksum in gouveatech_schema_migrations, rejects missing or changed applied migration files, and returns the IDs it applies. Rollback runs only the most recently applied migration's down() method and then removes its history row.

Concurrent MySQL runners use the MySQL advisory lock GET_LOCK and release it in a finally path. The current lock name serializes Persistence migrations across databases on the same MySQL server. SQLite uses BEGIN IMMEDIATE with a bounded busy timeout so another writer cannot pass the same migration check concurrently.

MySQL may implicitly commit DDL. The runner does not wrap MySQL migrations in a transaction or claim atomicity. If a MySQL migration fails after some DDL has committed, its history row is not written; inspect and reconcile the database before retrying. A rollback can also partially change MySQL schema before failing. SQLite migrations run inside a write transaction, but application code should still review driver-specific DDL behavior.

Migration files execute PHP when discovered. Keep the configured directory under application control, review migrations before running them, and do not accept uploaded or user-generated migration files. The runner records safe public error messages; previous exceptions may contain driver diagnostics and belong only in trusted logs.

## Multitenancy

The optional TenantConnectionResolver implements the public GouveaTech Multitenant connection-selection contract. Install Multitenant separately to use it. The resolver maps canonical typed tenant IDs, such as integer:42 and text:42, to configured connection names. The map is explicit and does not change across requests; use a request-scoped ConnectionRegistry.

Selecting a connection does not filter rows. A shared-database application must authorize the active tenant and include the required tenant predicate on every applicable read and write. TenantContext represents an identity snapshot, not authorization. This package does not claim automatic company isolation.

## Compatibility and security boundaries

- PHP 8.1–8.5; runtime dependencies are Core 0.1.x and DataLayer 0.1.x.
- MySQL and SQLite only. Other PDO drivers are rejected by the Persistence connection factory.
- No ORM, CLI, schema designer, connection pool, automatic reconnect, HTTP migration hook, authentication, authorization, or automatic row-level tenant isolation.
- Connection configuration should be built from reviewed environment or secret-manager values. PHP configuration files are executable code and must be trusted.
- The underlying DataLayer generic exception messages avoid exposing DSNs and SQL parameters. Do not expose previous exception messages or traces to clients.
- Keep connection objects inside the Core execution scope that created them. Externally retained references can delay PDO resource release.
- This package is pre-1.0. Its public APIs may change before 1.0.

## Development checks

~~~sh
composer install
composer check
composer validate --strict
composer audit --locked
~~~

The CI workflow tests PHP 8.1 through 8.5 on Ubuntu and Windows with SQLite, and runs an additional MySQL 8.4 integration job for each PHP version on Ubuntu. The MySQL job requires a disposable database whose name ends in _test. Tests and examples use synthetic data.

See CHANGELOG.md, CONTRIBUTING.md, and SECURITY.md.

## License

GouveaTech Persistence is available under the MIT License. See LICENSE.
