# Architecture

Persistence connects GouveaTech Core's execution scopes to GouveaTech DataLayer and adds the database tooling an application needs around it. It depends on `gouveatech/core` and `gouveatech/datalayer` only; `gouveatech/multitenant` and `gouveatech/brazilian-data` are optional. There are no circular dependencies: Core and DataLayer know nothing about Persistence.

```
Core (container, scopes) ──▶ Persistence ◀── DataLayer (Connection, QueryBuilder, Dialect)
                               │
                               ├─ Connection/   ConnectionFactory, ConnectionRegistry (SCOPED)
                               ├─ Transaction/  TransactionManager (SCOPED, one per connection)
                               ├─ Schema/       SchemaBuilder → Blueprint → Grammar (per dialect)
                               ├─ Migration/    MigrationDiscoverer, MigrationRunner (locks, batches)
                               ├─ Seeding/      SeederRunner, SeedContext, SeederInterface
                               ├─ Factory/      FakeData, Factory, BrazilianFakeData (optional)
                               ├─ Tenancy/      TenantConnectionResolver (optional Multitenant)
                               └─ Provider/     PersistenceServiceProvider
```

## Execution scopes

`PersistenceServiceProvider` registers `ConnectionFactory` as a singleton (configuration only, no connection) and `ConnectionRegistry` and `TransactionManager` as **scoped** services. Each Core work unit (HTTP request, CLI command, job) gets its own registry, which opens connections lazily and owns them. When the scope ends Core calls `ConnectionRegistry::close()`, which rolls back any open transaction, discards pending after-commit callbacks and drops the connections. Nothing database-related survives from one work unit to the next.

## Transactions

`TransactionManager` wraps one DataLayer `Connection`:

- level 0: no transaction; level 1: `beginTransaction()`; level ≥ 2: `SAVEPOINT gt_savepoint_{n}`.
- Each level has a callback list. Releasing a savepoint appends its callbacks to the parent level; rolling it back drops them. After the outermost commit the level-1 list runs in order; failures are collected into `AfterCommitException` after all callbacks ran.
- A rollback-only cause (savepoint that could not be restored or released, deadlock inside a savepoint) is kept and chained into the final exception, so a deadlock behind it is still recognised as retryable.
- Retries happen only at level 1, only for SQLSTATE `40001`/`40P01` anywhere in the exception chain, at most 10 attempts, with randomised back-off.
- The manager checks `Connection::inTransaction()` before starting and before committing, to detect transactions opened or ended outside it.

## Schema

`SchemaBuilder` collects a `Blueprint` through a closure, compiles it with `Grammar` for the connection's `Dialect` and runs the statements in order, returning them. Compilation never concatenates unvalidated text: identifiers go through `Connection::quoteIdentifier()` (undotted names only), defaults through `Connection::quoteValue()`, types and actions come from enums and closed lists. Unique and plain indexes are separate `CREATE INDEX` statements; foreign keys are inline at create time and `ALTER TABLE ... ADD CONSTRAINT` later (refused on SQLite). `SchemaInspector` (internal) answers `hasTable`/`hasColumn` from `information_schema` (current database or schema) or `sqlite_master`/`pragma_table_info`.

## Migrations

`MigrationDiscoverer` loads `YYYYMMDDHHMMSS_name.php` files that return a `MigrationInterface` and checksums them. `MigrationRunner`:

1. takes the dialect's lock (MySQL `GET_LOCK`, PostgreSQL `pg_try_advisory_lock` polled to a deadline, SQLite `BEGIN IMMEDIATE`);
2. creates or upgrades `gouveatech_schema_migrations` (`migration_id`, `checksum`, `applied_at`, `batch`);
3. validates applied history against the files (missing or changed files stop the run);
4. applies pending migrations as batch `MAX(batch) + 1`, each with its history row in one transaction on PostgreSQL;
5. rolls back by highest ID (`rollbackLast`) or by latest batch (`rollbackBatch`, legacy rows one at a time).

## Seeding and factories

`SeederRunner` runs seeders inside one `TransactionManager` transaction and keeps a call stack for cycle and depth checks. `SeedContext` exposes the connection, the shared `FakeData` and `afterCommit()`. `FakeData` is a SHA-256 counter stream (`sha256(seed:counter)`) with rejection sampling, so values are uniform and identical across platforms. `Factory` builds rows from `definition()`, states and overrides, validating that every value is a scalar or null, and inserts through `QueryBuilder::insert()`/`insertGetId()`. `BrazilianFakeData` computes CPF/CNPJ check digits and confirms every generated value with `gouveatech/brazilian-data` before returning it.

## Tests

- Unit tests (SQLite and per-dialect SQL rendering through a PDO that reports another driver name) cover transactions, schema compilation, hostile identifiers, seeding, factories and migration batches.
- `tests/Integration` runs one contract on SQLite, MySQL and PostgreSQL: schema with constraints, savepoint recovery, batches, migration atomicity and concurrent runners in separate processes; MySQL and PostgreSQL also run a real two-process deadlock and check that each after-commit callback runs exactly once.
- CI runs the database suites with `--fail-on-skipped`; failing tests are reported as check-run annotations.
