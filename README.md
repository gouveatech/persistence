# GouveaTech Persistence

Persistence integration and database migration tools for the GouveaTech PHP Framework, built on the GouveaTech DataLayer.

The latest stable release is **v0.3.0 source-available**. The published `v0.2.0` release remains under its original MIT terms.

## Requirements

- PHP 8.1 through 8.5.
- Composer 2.
- GouveaTech Core 0.2.x.
- GouveaTech DataLayer 0.3.x.
- PDO and the driver for the selected database: MySQL 8.0 or later (CI: 8.4), PostgreSQL (CI: 17; earlier versions are untested) or SQLite 3.35 or later (needed for `DROP COLUMN`).
- MIT + Commons Clause 1.0 + GouveaTech Commercial Integration and Attribution Addendum 1.0.

Runtime Composer dependencies are `gouveatech/core:^0.2.0` and `gouveatech/datalayer:^0.3.0`. PDO drivers are selected by the application: `pdo_mysql`, `pdo_pgsql` or `pdo_sqlite`. Optional packages: `gouveatech/multitenant:^0.2.0` for the explicit tenant connection resolver, and `gouveatech/brazilian-data:^0.3.0` (usually as a development dependency) for PT-BR synthetic documents in factories.

## Installation

Install the stable release from Packagist:

~~~sh
composer require gouveatech/persistence:0.3.0
~~~

To run the examples from a source checkout, install its development dependencies:

~~~sh
composer install
composer quickstart
~~~

The Quick Start uses an in-memory SQLite database and synthetic data.

## Quick Start

From the package checkout, the Quick Start boots Core, registers the Persistence provider, runs a versioned migration, performs CRUD through DataLayer, commits a transaction, and handles a database error without printing driver diagnostics:

~~~sh
composer quickstart
~~~

The example source is in examples/integration/bin/demo.php. A separate request example demonstrates a scoped DataLayer connection through the public HTTP and MVC providers:

~~~sh
composer demo:mvc
~~~

That example creates a temporary SQLite file, makes an MVC request, checks HTML escaping, and removes the temporary database. A third example shows the schema builder, a seeder with a factory, nested transactions and after-commit callbacks:

~~~sh
composer demo:data
~~~

All examples also run from an installed copy, for example `php vendor/gouveatech/persistence/examples/data/bin/demo.php`.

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

## Data access

The package does not implement another PDO wrapper or query builder. It returns DataLayer Connection instances, with joins, grouped conditions, aggregates, row locks and pagination:

~~~php
$connection->table('orders')
    ->where('company_id', '=', $companyId)
    ->where('status', '=', 'open')
    ->orderBy('id')
    ->get();
~~~

Use prepared parameters for raw SQL values. SQL identifiers cannot be bound as parameters. Neither package adds automatic tenant predicates. See the DataLayer README for the query builder and the differences between MySQL, PostgreSQL and SQLite.

## Transactions

`TransactionManager` adds nested transactions to a DataLayer connection. Get the scoped instance from the container (`TransactionManager::class`, the default connection) or from the registry (`$connections->transactions('name')`):

~~~php
use GouveaTech\DataLayer\Connection;
use GouveaTech\DataLayer\Exception\QueryException;
use GouveaTech\Persistence\Transaction\TransactionManager;

$transactions = $application->container()->get(TransactionManager::class);

$orderId = $transactions->transaction(function (Connection $db) use ($transactions, $companyId, $mailer): int {
    $id = $db->table('orders')->insertGetId(['company_id' => $companyId, 'total' => '90.00']);

    try {
        // A nested level is a savepoint: if it fails, only this level is undone.
        $transactions->transaction(function (Connection $db) use ($id): void {
            $db->table('loyalty_points')->insert(['order_id' => $id, 'points' => 9]);
        });
    } catch (QueryException) {
        // The order is still there; the outer transaction continues.
    }

    // Runs once, only after the outermost transaction commits; discarded if anything rolls it back.
    $transactions->afterCommit(static fn () => $mailer->sendOrderConfirmation($id)); // your own service

    return $id;
}, attempts: 3);
~~~

- The outermost level is a real transaction; inner levels are `SAVEPOINT`s, released on success and rolled back on failure. On PostgreSQL this also recovers a transaction aborted by a failed statement.
- `afterCommit()` callbacks run in registration order after the outermost commit. Callbacks registered in a level that rolls back are discarded with it. Outside a transaction a callback runs immediately. If a callback throws, the others still run and an `AfterCommitException` is raised: the data **is** committed (`$e->result` holds the return value, `$e->failures` the exceptions); never retry the transaction because of it.
- `attempts` (1–10, outermost level only) retries the whole transaction after a deadlock or serialization failure (SQLSTATE `40001`, `40P01`), with a short random back-off. Every attempt starts over and the failed attempt's callbacks are discarded, so keep side effects in `afterCommit()`. Other errors are never retried.
- A deadlock inside a savepoint makes the transaction rollback-only: MySQL has already rolled the whole transaction back on the server, so continuing would commit a partial result. The outer level then fails (and is retried when `attempts` allows).
- If a savepoint cannot be restored or released, the transaction becomes rollback-only and a `TransactionRollbackException`/`TransactionStateException` explains why.
- The manager refuses to start when a transaction it did not open is active, and fails if the callback commits or rolls back the connection itself. Do not mix `Connection::transaction()`/`beginTransaction()` with the manager on the same connection.
- At the end of a Core work unit the registry rolls back any transaction still open and discards pending callbacks; a scope never leaks a transaction into the next one.

## Schema builder

`SchemaBuilder` writes portable DDL for MySQL, PostgreSQL and SQLite. Use it in migrations:

~~~php
use GouveaTech\Persistence\Schema\Blueprint;
use GouveaTech\Persistence\Schema\SchemaBuilder;

$schema = new SchemaBuilder($connection);
$schema->create('orders', static function (Blueprint $table): void {
    $table->id();
    $table->foreignId('customer_id')->references('customers')->onDelete('cascade');
    $table->string('code', 40)->unique();
    $table->decimal('total', 12, 2)->default('0.00');
    $table->boolean('paid')->default(false);
    $table->json('payload')->nullable();
    $table->dateTime('placed_at')->useCurrent();
    $table->timestamps();
    $table->index(['customer_id', 'placed_at']);
});

$schema->table('orders', static function (Blueprint $table): void {
    $table->string('note')->nullable();
    $table->renameColumn('code', 'reference');
});

$schema->hasTable('orders');          // true
$schema->createStatements('t', $fn);  // preview the SQL without running it
~~~

Column types: `id`, `foreignId`, `smallInteger`, `integer`, `bigInteger`, `decimal`, `double`, `boolean`, `string`, `text`, `date`, `dateTime`, `timestamps`, `json`, `uuid`, `binary`; modifiers `nullable`, `default`, `useCurrent`, `unsigned`, `unique`, `index`, `references`. Table changes: `dropColumn`, `renameColumn`, `dropIndex`/`dropUnique`, `dropForeign`, `foreign`, plus `rename()`, `drop()` and `dropIfExists()`.

| Type | MySQL | PostgreSQL | SQLite |
|---|---|---|---|
| `id` | `BIGINT UNSIGNED AUTO_INCREMENT` | `BIGINT GENERATED BY DEFAULT AS IDENTITY` | `INTEGER PRIMARY KEY AUTOINCREMENT` |
| `boolean` | `TINYINT(1)` | `BOOLEAN` | `INTEGER CHECK (col IN (0, 1))` |
| `decimal` | `DECIMAL(p, s)` | `NUMERIC(p, s)` | `NUMERIC` affinity (precision not enforced) |
| `dateTime` | `DATETIME` | `TIMESTAMP(0) WITHOUT TIME ZONE` | `TEXT` |
| `json` / `uuid` | `JSON` / `CHAR(36)` | `JSONB` / `UUID` | `TEXT` / `TEXT` |
| `unsigned` | `UNSIGNED` | `CHECK (col >= 0)` | `CHECK (col >= 0)` |

Every identifier is validated and quoted, and every default is quoted by the driver, so no definition can inject SQL. Generated index names are `{table}_{columns}_{index|unique|foreign}`, shortened with a hash past 60 characters. Rules worth knowing:

- **MySQL commits each DDL statement implicitly.** If a `create()` or `table()` call fails part-way, the earlier statements stay applied; the `SchemaException` says which statement failed. PostgreSQL and SQLite run DDL transactionally inside a migration.
- MySQL reuses an index you create for a foreign key and drops its implicit one; such an index cannot be dropped until the foreign key is. Drop the foreign key first.
- SQLite cannot add or drop foreign keys on an existing table, add a `NOT NULL` column without a default, or add a `useCurrent()` column (SQLite accepts it on an empty table and fails once it has rows): those changes are refused (`UnsupportedSchemaOperationException`). Rebuild the table in a migration instead. SQLite enforces foreign keys only after `PRAGMA foreign_keys = ON` on each connection.
- `text`, `json` and `binary` columns accept no default (MySQL refuses them). `useCurrent()` uses the database session's time zone; store UTC.

## Migrations

Migration files are trusted PHP code named with a UTC timestamp and a lowercase description, for example 20261218000100_create_notes.php. Each file must return a fresh anonymous `MigrationInterface` instance with `up()` and `down()` methods. Use `return new class implements MigrationInterface`; avoid named migration classes because repeated discovery uses `require` and can redeclare a named class in the same PHP process.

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
$appliedIds = $runner->migrate();          // one batch
$rolledBackIds = $runner->rollbackBatch(); // undo the latest batch, newest first
$rolledBackId = $runner->rollbackLast();   // undo only the highest applied ID
~~~

Every `migrate()` call that applies something records its migrations as one batch (a `batch` column in the history table). `rollbackBatch()` undoes exactly that batch. History tables created by 0.1 gain the column automatically on the next run; their rows have no batch and are rolled back one at a time, newest ID first. Migrations must not open, commit or roll back transactions themselves: the runner manages them.

The runner sorts versions deterministically, stores each applied ID and SHA-256 checksum in `gouveatech_schema_migrations`, rejects missing or changed applied migration files, and returns the IDs it applies. `rollbackLast()` runs `down()` for the highest-version ID still recorded as applied, using PHP string ordering, and then removes that history row. This means the selected migration is not necessarily the one applied latest by wall-clock time if older migration files are introduced later.

Concurrent runners are serialised: MySQL uses the advisory lock GET_LOCK, PostgreSQL a session advisory lock (`pg_try_advisory_lock`, polled until the timeout) and SQLite `BEGIN IMMEDIATE` with a bounded busy timeout. Locks are released in a finally path. The MySQL lock name serialises Persistence migrations across databases on the same server; PostgreSQL advisory locks are per database. CI starts two runner processes at once against each database and checks that every migration is applied exactly once.

On PostgreSQL each migration and its history row run in one transaction: a failing migration leaves no trace. On SQLite the whole run is one transaction.

MySQL may implicitly commit DDL. The runner does not wrap MySQL migrations in a transaction or claim atomicity. If a MySQL migration fails after some DDL has committed, its history row is not written and another `migrate()` call starts that migration's `up()` from the beginning. **Inspect and reconcile the schema and data before retrying.** Persistence has no automatic recovery for partial MySQL migrations; write `up()` operations to be safely repeatable where practical. A rollback can also partially change MySQL schema before failing. SQLite migrations run inside a write transaction, but application code should still review driver-specific DDL behavior.

Migration files execute PHP when discovered. Keep the configured directory under application control, review migrations before running them, and do not accept uploaded or user-generated migration files. Discovery validates and loads files in sorted order; a valid migration may be loaded before a later invalid filename is rejected. The runner records safe public error messages; previous exceptions may contain driver diagnostics and belong only in trusted logs.

### Known migration limitations and deferred improvements

These contracts and gaps are known in this release; none implies automatic repair or a broader migration guarantee:

- **N1 — Partial MySQL failure:** a failed migration may leave committed DDL or data without a history row. Inspect and reconcile the database before retrying; there is no persisted in-progress state or automatic recovery.
- **N2 — Migration class loading:** return an anonymous migration instance. Requiring a file with a named class more than once can cause a fatal class redeclaration.
- **N3 — Validation order:** migration files are loaded while their names are validated. Earlier valid files may execute during discovery before a later invalid name stops the scan. Pre-validating the complete file list is a possible improvement.
- **N4 — Rollback selection:** `rollbackLast()` selects the highest applied migration ID in PHP string order, not by `applied_at` or actual execution chronology. Use `rollbackBatch()` to undo exactly what the last `migrate()` applied.
- **N5 — MySQL lock scope:** the MySQL advisory lock name is server-wide, so migrations against different schemas on the same MySQL server serialize. PostgreSQL advisory locks are per database.
- **N6 — Connection credentials in objects:** `ConnectionConfig`, `ConnectionFactory`, and `PersistenceServiceProvider` instances may contain database credentials. Do not serialize or `var_export()` these objects, dump/export them, or write them to logs.
- **N7 — Chained exception diagnostics:** previous PDO exceptions and traces can contain connection arguments, including a password on PHP 8.1 when exception arguments are enabled. Expose only sanitized public messages; do not log or return previous exception objects or traces to untrusted users.
- **N8 — MySQL lock release failure:** a failed `RELEASE_LOCK` can be surfaced as `MigrationLockException` and obscure the active migration error at the top level. The exception chain is diagnostic data and must remain private.
- **N9 — Test coverage boundary:** regression coverage includes wildcard directory names, Linux symbolic-link rejection, MySQL collation ordering and concurrent runner processes on MySQL, PostgreSQL and SQLite. Adversarial traversal cases remain candidates for more coverage.
- **N10 — Batch failure reporting:** when a later migration in a batch fails, earlier migrations may already be recorded as applied, but `MigrationExecutionException` does not list those earlier IDs. Check the migration history before retrying the batch.

## Seeders and factories

Factories build synthetic rows; seeders insert them in one transaction. Both use `FakeData`, a deterministic generator: the same seed gives the same data on every machine, which keeps tests reproducible.

~~~php
use GouveaTech\Persistence\Factory\Factory;
use GouveaTech\Persistence\Factory\FakeData;
use GouveaTech\Persistence\Seeding\SeedContext;
use GouveaTech\Persistence\Seeding\SeederInterface;
use GouveaTech\Persistence\Seeding\SeederRunner;

final class CustomerFactory extends Factory
{
    public function table(): string
    {
        return 'customers';
    }

    protected function definition(FakeData $fake, int $sequence): array
    {
        $name = $fake->name();

        return ['name' => $name, 'email' => $fake->email($name), 'active' => true];
    }
}

final class DatabaseSeeder implements SeederInterface
{
    public function run(SeedContext $context): void
    {
        CustomerFactory::new($context->fake())->count(10)->create($context->connection());
        CustomerFactory::new($context->fake())->state(['active' => false])->create($context->connection());
        $context->call(OrderSeeder::class);
    }
}

(new SeederRunner($transactions, new FakeData('local-dev')))->run(DatabaseSeeder::class);
~~~

- `make()` builds rows without the database; `create()` inserts them and reads back the generated key. `state()` and `count()` return copies; a state is an array of values or a Closure that receives the row.
- `SeederRunner::run()` runs every seeder, and the ones they `call()`, in one transaction (a savepoint if one is already open): a failure leaves nothing behind and `afterCommit()` callbacks never run. Cycles and nesting deeper than 32 levels are refused. Seeders given by class name are created with `new`, or through a resolver callable (for example a container lookup).
- `FakeData` is deterministic and **not** cryptographically secure: never use it for tokens or secrets. E-mail addresses use the reserved `example.test` domain.
- With `gouveatech/brazilian-data` installed, `BrazilianFakeData` generates CPF, CNPJ, CEP and phone numbers that pass that package's validation, formatted or as digits. **Valid check digits mean a generated CPF or CNPJ can coincide with a real person's or company's.** Use them only in test databases and never send them to government, payment or credit services.
- Never run seeders against a production database: the runner cannot tell, and the data is fake.

## Multitenancy

The optional TenantConnectionResolver implements the public GouveaTech Multitenant connection-selection contract. Install Multitenant separately to use it. The resolver maps canonical typed tenant IDs, such as integer:42 and text:42, to configured connection names. The map is explicit and does not change across requests; use a request-scoped ConnectionRegistry.

Selecting a connection does not filter rows. A shared-database application must authorize the active tenant and include the required tenant predicate on every applicable read and write. TenantContext represents an identity snapshot, not authorization. This package does not claim automatic company isolation.

## Compatibility and security boundaries

- PHP 8.1–8.5; runtime dependencies are Core 0.2.x and DataLayer 0.3.x.
- MySQL, PostgreSQL and SQLite only. Other PDO drivers are rejected by the Persistence connection factory. MariaDB speaks the MySQL protocol but is not part of the CI matrix; MariaDB before 10.5 lacks `RENAME COLUMN`.
- No ORM, CLI, connection pool, automatic reconnect, HTTP migration hook, authentication, authorization, or automatic row-level tenant isolation.
- 0.1 code keeps working: every 0.1 API is unchanged. `TransactionManager` is a new, separate entry point; plain `Connection::transaction()` still refuses nesting.
- Connection configuration should be built from reviewed environment or secret-manager values. PHP configuration files are executable code and must be trusted.
- The underlying DataLayer generic exception messages avoid exposing DSNs and SQL parameters. Do not expose previous exception messages or traces to clients.
- Keep connection objects inside the Core execution scope that created them. Externally retained references can delay PDO resource release.
- This package is pre-1.0. Its public APIs may change before 1.0.

## Development checks

~~~sh
composer install
composer check            # validate, lint, tests (SQLite), PHPStan max, audit, examples
composer consumer-check   # install the git archive in a clean project and run the examples there
~~~

CI tests PHP 8.1 through 8.5 on Ubuntu and Windows with SQLite, runs the whole suite against real MySQL 8.4 and PostgreSQL 17 servers for each PHP version (a missing server fails the job instead of skipping), checks a clean Composer consumer on Ubuntu and Windows, and runs the GouveaTech Code Audit. The database suites include real deadlocks between two processes and concurrent migration runners. To run them locally, set `GT_PERSISTENCE_MYSQL_DSN` / `GT_PERSISTENCE_PGSQL_DSN` (plus `_USER` and `_PASSWORD`) to disposable databases whose names end in `_test`; the tests create and drop tables there. Tests and examples use synthetic data.

See [ARCHITECTURE.md](ARCHITECTURE.md), [THREAT-MODEL.md](THREAT-MODEL.md), [docs/ai](docs/ai/index.md), [CHANGELOG.md](CHANGELOG.md), [CONTRIBUTING.md](CONTRIBUTING.md) and [SECURITY.md](SECURITY.md).

## License

Starting with `v0.3.0`, this package is source-available under the MIT License,
Commons Clause 1.0 and GouveaTech Commercial Integration and Attribution
Addendum 1.0. The terms permit free use, modification and integration in
commercial software and SaaS, while restricting sale of the library itself or
a substantially equivalent derivative. Retain the included copyright,
license and attribution notices. This combined license is not approved by the
Open Source Initiative.

The published `v0.2.0` release remains under its original MIT terms. See
[LICENSE](LICENSE) for the complete terms for this version.
