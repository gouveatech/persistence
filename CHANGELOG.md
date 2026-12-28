# Changelog

All notable changes to this project are documented here. This project follows [Semantic Versioning](https://semver.org/); before 1.0, a minor version may contain breaking changes, which are listed explicitly.

## 0.3.0 — 2026-12-28

### Changed

- The license is now source-available under MIT + Commons Clause 1.0 + GouveaTech Commercial Integration and Attribution Addendum 1.0. The published `v0.2.0` release remains under its original MIT terms.
- Updated the supported Core, DataLayer, Brazilian Data, HTTP, Multitenant and MVC dependencies to their current public stable series. Runtime APIs and behavior are unchanged.

## 0.2.0 — 2026-12-21

### Added

- `TransactionManager`: nested transactions through savepoints, `afterCommit()` callbacks that run only after the outermost commit and are discarded with rolled-back levels, retries of deadlocks and serialization failures (SQLSTATE `40001`/`40P01`) at the outermost level, rollback-only state when a level cannot be undone or deadlocks, and detection of transactions opened or ended behind the manager's back. Available per Core work unit as `TransactionManager::class` and through `ConnectionRegistry::transactions()`.
- `ConnectionRegistry::close()` rolls back transactions left open at the end of a work unit and discards their callbacks.
- PostgreSQL connections; PostgreSQL migrations under a session advisory lock, each migration atomic with its history row.
- `SchemaBuilder`, `Blueprint`, `ColumnDefinition` and `ForeignKeyDefinition`: portable `CREATE`/`ALTER`/`RENAME`/`DROP` DDL for MySQL, PostgreSQL and SQLite with validated identifiers, driver-quoted defaults, deterministic index names and explicit refusal of changes SQLite cannot make.
- Migration batches: `MigrationRunner::rollbackBatch()`; 0.1 history tables gain a `batch` column on the next run.
- Seeding: `SeederInterface`, `SeedContext` and `SeederRunner` (one transaction, nested `call()`, cycle and depth guards, optional resolver).
- Factories: deterministic `FakeData`, `Factory` (`state`, `count`, `make`, `create` with generated keys) and optional `BrazilianFakeData` (CPF, CNPJ, CEP, phones) through `gouveatech/brazilian-data`.
- New exceptions: `TransactionStateException`, `TransactionRollbackException`, `AfterCommitException`, `SchemaException`, `UnsupportedSchemaOperationException`, `SeederException`, `FactoryException`.
- `examples/data`, `ARCHITECTURE.md`, `THREAT-MODEL.md`, `docs/ai/`, a consumer check (`composer consumer-check`) and CI against real MySQL 8.4 and PostgreSQL 17 with multi-process deadlock and concurrent-migration tests.

### Changed

- Requires `gouveatech/datalayer` ^0.2.0. Note DataLayer's MySQL behaviour change: `UPDATE` counts now report matched rows.
- The distributed package no longer contains tests, scripts, CI files or the lock file.

### Fixed

- Distributed examples required the package's own `vendor/autoload.php` and failed from an installed copy; they now find the consumer's autoloader and register the MVC example's controller.

### Compatibility

Every 0.1 public API keeps its signature and behaviour. `MigrationRunner::rollbackLast()` still selects the highest applied ID. Plain `Connection::transaction()` still refuses nesting; nested transactions are opt-in through `TransactionManager`.

## 0.1.0 — 2026-12-18

- First stable public release of GouveaTech Persistence.
- Add a Core service provider with lazy DataLayer connection creation and per-work-unit connection registries.
- Add explicit MySQL and SQLite migration discovery, execution history, SHA-256 integrity checks, migration locks, and a highest-version rollback API.
- Add an optional explicit tenant-to-connection adapter for GouveaTech Multitenant without automatic row filtering.
- Handle literal glob metacharacters in migration directory paths while preserving deterministic ordering and path/symlink checks.
- Make rollback ordering independent of database collation and add SQLite and MySQL collation regressions.
- Include synthetic integration examples and CI for PHP 8.1–8.5 on Ubuntu and Windows, with MySQL 8.4 coverage.
- Document installation, security boundaries, migration semantics, and known limitations N1–N10.
