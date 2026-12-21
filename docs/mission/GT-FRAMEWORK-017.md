# GT-FRAMEWORK-017: data layer evolution (DataLayer 0.2.0 + Persistence 0.2.0)

**Retomada:** implementation, documentation, homologation and CI finished and proven (DataLayer `e6f0552`, Persistence `108d7cc`, 18/18 green CI jobs in each). Decided: SemVer candidates 0.2.0 for both packages, released in order DataLayer → Persistence. Blocked on: the independent audit. Next step: audit, then the release steps in section 8.

Mission: Wave 1, lane 1B of the framework roadmap. Evolve `gouveatech/datalayer` and `gouveatech/persistence` without breaking their published 0.1.0 APIs. No tag, release or Packagist version is created before the independent audit.

Date: 2026-12-21. Agent: Claudinho (Claude Code). Commit identity: Angelo Gouvea (noreply), no AI co-authorship.

## 1. Preflight

- Governance: `gt_governanca.py inicio` for both repositories (mission GT-FRAMEWORK-017); no pending changes or reservations from other agents; both `main` branches in sync with `origin`.
- Published baseline: DataLayer v0.1.0, Persistence v0.1.0, Core v0.1.0, Multitenant v0.1.0, BrazilianData v0.2.0 (all stable on Packagist).
- Consumers: Persistence is the only GouveaTech package depending on DataLayer. No production application was modified.
- Baseline before changes: DataLayer 0.1.0 suite green; Persistence 27 tests (8 skipped without MySQL), PHPStan max clean, audit clean.

## 2. Commits

### DataLayer (`github.com/gouveatech/datalayer`, branch `main`)

| Commit | Content |
|---|---|
| `b96b614` | PostgreSQL, joins, grouped AND/OR conditions, aggregates, GROUP BY/HAVING, row locks, `insertGetId`, `toSql`, dialect handling, integration suites, CI. |
| `4899909` | Fix: distributed examples failed from a consumer install (pre-existing 0.1.0 defect); tests made PHP 8.1 compatible. |
| `c28b1d9` | `dev-main` alias `0.2.x-dev`. CI 50862761470 failed (lock hash outdated), fixed by the next commit. |
| `e7afb86` | Lock hash refreshed. |
| `e6f0552` | README (EN/PT-BR), CHANGELOG, SECURITY, ARCHITECTURE, THREAT-MODEL, `docs/ai`. **Candidate HEAD.** |

### Persistence (`github.com/gouveatech/persistence`, branch `main`)

| Commit | Content |
|---|---|
| `59a7ecc` | TransactionManager (savepoints, afterCommit, retries), SchemaBuilder, PostgreSQL migrations, migration batches, seeders, factories, BrazilianFakeData, examples fix, distribution exclusions, consumer check, CI with MySQL 8.4 + PostgreSQL 17. |
| `cc0d9fd` | CI: failed database tests reported as check-run annotations (logs are not readable without authentication). |
| `441d857` | Test: MySQL refuses to drop an index it adopted for a foreign key (found by the first real-MySQL CI run). |
| `451e712` | Documentation; lock DataLayer candidate `e6f0552`. |
| `108d7cc` | Fix: refuse adding a `CURRENT_TIMESTAMP` column to an existing SQLite table (found in the final review). **Candidate HEAD.** |

## 3. Delivered features

### DataLayer 0.2.0

- **PostgreSQL** (`ConnectionConfig::pgsql`, sslmode, UTF-8), MySQL and SQLite compatibility, `Dialect` enum.
- **INNER/LEFT JOIN** (`join`, `leftJoin`, `joinOn`, `leftJoinOn` with `Conditions`), table aliases, `col AS alias`.
- **Grouped AND/OR**: `or*` variants and nested `whereGroup`/`orWhereGroup`, always parenthesised.
- **GROUP BY / HAVING** with whitelisted aggregates; `count()`/`paginate()` consistent for grouped queries.
- **SELECT FOR UPDATE** with `NOWAIT`, `SKIP LOCKED`, `OF`; refused on SQLite and outside transactions.
- **Safe bindings and identifiers**: positional bindings everywhere, identifier grammar in every entry point, PostgreSQL 63-byte limit, `quoteValue()` for DDL literals.
- **Dialect differences**: `RETURNING` on PostgreSQL, MySQL `FOUND_ROWS` so update counts match the other databases, native prepares on MySQL and PostgreSQL.
- Not duplicated: existing `where`, `whereIn`, `orderBy`, `limit`, `paginate`, CRUD guards and transactions were kept and extended, not rewritten as parallel APIs.

### Persistence 0.2.0

- **Nested transactions with savepoints** (`TransactionManager`).
- **`afterCommit()`**: runs only after the outermost commit; discarded with rolled-back levels and failed retry attempts; failures collected in `AfterCommitException` without undoing the commit.
- **Deadlock/serialization retries** at the outermost level; rollback-only after a deadlock inside a savepoint (MySQL already rolled the whole transaction back).
- **SchemaBuilder** for MySQL, PostgreSQL and SQLite.
- **Migration rollback by batch** (`rollbackBatch`), in-place upgrade of 0.1 history tables, PostgreSQL advisory lock and per-migration atomicity.
- **Seeders** in one transaction with cycle and depth guards.
- **Factories with synthetic data** (deterministic `FakeData`).
- **Optional BrazilianData integration** (`BrazilianFakeData`: CPF, CNPJ, CEP, phones validated by `gouveatech/brazilian-data`).
- **ExecutionScope isolation**: `ConnectionRegistry` and `TransactionManager` are scoped; scope end rolls back open transactions and discards callbacks (tested across two Core work units).

## 4. Homologation

### Local (Windows 11, PHP 8.5.13 and 8.1.25)

| Gate | DataLayer `e6f0552` | Persistence `108d7cc` |
|---|---|---|
| `composer validate --strict` | ok | ok |
| `composer audit --locked` (online) | no advisories | no advisories |
| PHPStan level max, no baseline, no ignores | 0 errors | 0 errors |
| PHPUnit (PHP 8.5) | 82 tests, 339 assertions; 21 skipped = MySQL/PostgreSQL suites without a local server | 77 tests, 9852 assertions; 20 skipped = MySQL/PostgreSQL suites |
| PHPUnit (PHP 8.1) | 82 tests ok | 77 tests ok |
| PHP lint | ok | 69 files ok |
| Examples | 8/8 | 3/3 (integration, mvc, data) on 8.5 and 8.1 |

On PHP 8.1 the multi-process tests got the 8.1 extensions through `PHPRC`, because the local 8.1 binary has no php.ini of its own; CI runs them with its configured PHP.
| Consumer check (git archive → clean project → examples) | passed | passed |
| Code Audit `scan --changed` | 0 findings | 0 findings |
| `git-meta` (`origin/main..HEAD`, owner policy) | 0 findings | 0 findings |

The local MariaDB 10.4 was used only through session TEMPORARY tables for the DataLayer MySQL contract (9/9). No database, worktree, instance or server was created. PostgreSQL ran in CI only.

### CI (GitHub Actions)

- DataLayer run **50869201457** on `e6f0552`: 18/18 jobs successful.
- Persistence run **50870189139** on `108d7cc`: 18/18 jobs successful.
- Each run: quality on Ubuntu and Windows × PHP 8.1–8.5 (10 jobs); real **MySQL 8.4 + PostgreSQL 17** × PHP 8.1–8.5 with `--fail-on-skipped` (5 jobs); Composer consumer on Ubuntu and Windows (2); Code Audit v1.1.0 scan and git-meta (1).

### What the database suites prove (real servers)

- Schema builder: tables, unique and foreign keys, `ON DELETE CASCADE`, unsigned/CHECK, defaults, alter/rename/drop on each engine.
- Savepoints: a failed statement inside a nested level (aborting the transaction on PostgreSQL) is recovered; callbacks of that level are discarded.
- **Concurrency**: a real deadlock between two PHP processes is retried; final counters are exact and each after-commit callback ran exactly once. Two concurrent `migrate()` processes apply every migration once (MySQL, PostgreSQL, SQLite). DataLayer: NOWAIT refusal, SKIP LOCKED, lock release after commit, 3 processes × 30 locked increments = 90.
- Migrations: batch rollback; a failing migration leaves no table on PostgreSQL and SQLite and leaves the table on MySQL (implicit DDL commit), never a history row.
- Connection failures: unreachable server gives a generic `ConnectionException` with no DSN or credentials (existing test).

## 5. Defects found and fixed in this mission

1. DataLayer examples failed from an installed copy (pre-existing in 0.1.0). Fixed in `4899909`.
2. Persistence examples failed from an installed copy (pre-existing in 0.1.0). Fixed in `59a7ecc` (`examples/bootstrap.php`, MVC controller autoload).
3. Persistence 0.1.0 distributed tests, CI files and the lock file. Fixed in `59a7ecc` (export-ignore, verified by the consumer check).
4. Rollback-only failures lost the deadlock cause, so a deadlock swallowed inside a savepoint was not retried. Fixed before commit (cause chained).
5. Tests used PHP 8.2-only `null` return types (would fail on 8.1). Fixed in both packages.
6. `FakeData::int()` could overflow on extreme ranges. Fixed before commit.
7. SQLite `ADD COLUMN ... DEFAULT CURRENT_TIMESTAMP` passes on an empty table and fails once the table has rows. Now refused at compile time (`108d7cc`).

No known correctable defect remains open.

## 6. Compatibility

- Every DataLayer 0.1 and Persistence 0.1 public API keeps its signature. The **unchanged Persistence 0.1.0 suite passed against DataLayer 0.2.0** before any Persistence change.
- One documented DataLayer behaviour change: MySQL `UPDATE` counts are matched rows (`MYSQL_ATTR_FOUND_ROWS`); opt out with `PDO::MYSQL_ATTR_FOUND_ROWS => false`. This is why the version is a minor bump (0.2.0) under pre-1.0 SemVer.
- Integration: Core 0.1.0 (scopes, provider), DataLayer 0.2 candidate, Multitenant 0.1.0 (`TenantConnectionResolverTest`), MVC/HTTP 0.1.0 (MVC example) and BrazilianData 0.2.0 (factories) all exercised. No circular dependency (DataLayer has no dependencies; Core and DataLayer do not know Persistence); no external framework.
- Dependencies are stable published versions except the DataLayer candidate itself, which Persistence takes from `dev-main` (`0.2.x-dev`, locked at `e6f0552`) until DataLayer 0.2.0 is tagged.

## 7. Limits and consumer responsibilities (documented in README, SECURITY, THREAT-MODEL)

- No automatic tenant isolation in either package; every query and every joined table must be filtered by the authorised tenant.
- MySQL commits DDL implicitly: partial migrations and partial `SchemaBuilder` calls are possible (N1).
- SQLite: no row locks (`forUpdate` refused), no foreign-key changes on existing tables, foreign keys only with `PRAGMA foreign_keys = ON`, `DROP COLUMN` needs 3.35.
- `LIKE` case sensitivity, boolean and decimal representations differ per driver.
- MariaDB is not in the CI matrix (versions before 10.5 lack `RENAME COLUMN`).
- PostgreSQL versions other than 17 are untested.
- Synthetic CPF/CNPJ may coincide with real numbers; test databases only.
- `FakeData` is deterministic, not a secure random source.

## 8. Release order after the audit (not executed)

1. DataLayer: tag `v0.2.0` on the audited commit (CHANGELOG date set), GitHub Release, Packagist update.
2. Persistence: replace `"gouveatech/datalayer": "^0.2.0@dev"` with `"^0.2.0"`, remove the VCS repository entry from `composer.json` and from `scripts/consumer-check.php`, `composer update gouveatech/datalayer`, run all gates and CI, then tag `v0.2.0`.
3. Update the framework inventory.

## 9. Governance

Reservations of both repositories released at the end of the mission. Files changed: only inside `datalayer/` and `persistence/` (plus the inventory entry in the parent repository). No production application, server or database was touched.
