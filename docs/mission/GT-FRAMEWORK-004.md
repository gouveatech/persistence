# GT-FRAMEWORK-004 — Persistence and migrations

**Status:** local candidate complete; awaiting public repository creation, push, remote CI, and independent review. This report does not declare the package ready for audit.

## Candidate

- Package: `gouveatech/persistence`
- Namespace: `GouveaTech\Persistence`
- Supported PHP: `>=8.1 <8.6`
- License: MIT
- Code candidate: `d5734106e0db044f1d3545f7ce07b4ccc13b5f12` (`feat: add persistence integration and migrations`)
- Branch: `main`
- Repository path: `C:\xampp\htdocs\gouveatech\persistence`
- Remote: none configured; the GitHub repository could not be created through the available GitHub connector, which has read and existing-repository mutation tools but no repository-creation operation. `gh` CLI is not installed.

The mission-authorized GitHub lookup for `gouveatech/persistence` returned HTTP 404. No push or remote CI run was possible. The candidate remains local and has no published version, tag, GitHub Release, or Packagist entry.

## Reused public packages

Composer installed public package releases from Packagist without path repositories or local substitutions. The lockfile records:

| Package | Version | Locked source reference |
|---|---:|---|
| `gouveatech/core` | `v0.1.0` | `e03116a64232126ba6fedffca6709a9e9142c47c` |
| `gouveatech/datalayer` | `v0.1.0` | `500d94c234f697940219ac1b8cd71d2fc5e8879a` |
| `gouveatech/http` | `v0.1.0` | `caa27f3def185970f5f816efff54e8eaab0c6091` |
| `gouveatech/mvc` | `v0.1.0` | `2ffd4d3ca38def00668e1c0c5ff09bd64bae400c` |
| `gouveatech/multitenant` | `v0.1.0` | `d4116449e9e3654d64ba9c050632b157e91d66b4` |

DataLayer supplies connection configuration, query operations, CRUD, and transactions; this package adds no second PDO wrapper or query builder. Core supplies provider registration, PSR-11 resolution, and work-unit scopes. HTTP and MVC are exercised by an optional example rather than required runtime dependencies. Multitenant integration uses its explicit tenant-to-connection contract and makes no automatic row-isolation claim. No sibling library was modified.

## Delivered

- A Core service provider with lazy connection creation, named MySQL/SQLite configurations, and a per-work-unit connection registry that releases owned references at scope disposal.
- A deterministic timestamp-based migration discoverer and runner with a history table, SHA-256 checksums, refusal of missing or changed applied migrations, pending execution, and rollback of the latest migration.
- MySQL advisory locking and SQLite `BEGIN IMMEDIATE` locking to guard concurrent migration runs.
- Explicit MySQL DDL failure behavior: DDL may implicitly commit, so the runner does not promise atomic migrations and requires manual inspection/reconciliation after partial failure.
- An explicit optional tenant ID to connection-name resolver. It does not add predicates or isolate tenant rows.
- Synthetic SQLite Quick Start and optional HTTP/MVC examples demonstrating boot, provider registration, migration execution, DataLayer CRUD, transactions, safe error handling, HTML escaping, and request-scoped access.
- English README, changelog, MIT license, security policy, contribution guide, test suite, linting, static analysis, and CI workflow.

Known contract boundaries include MySQL and SQLite only; trusted executable PHP migration files; no automatic migration execution in HTTP requests; no ORM, CLI, schema builder, pooling, auto-reconnect, nested DataLayer transactions/savepoints, authentication/authorization, or automatic tenant filtering; and possible delayed PDO release if callers retain references beyond their Core scope.

## Local verification

| Check | Result |
|---|---|
| `composer check` | Passed: metadata validation, lint (30 PHP files), PHPUnit, PHPStan, locked audit, Quick Start, and MVC demo. |
| PHPUnit | 18 tests and 42 assertions passed; 4 MySQL integration tests skipped locally because no MySQL DSN/service was available. |
| PHPStan | Passed with no errors. |
| `composer validate --strict` | Passed. |
| `composer audit --locked` | Passed; no advisories reported. |
| Quick Start (`composer quickstart`) | Passed with in-memory SQLite and synthetic data; migration and CRUD/transaction path completed. |
| MVC demo (`composer demo:mvc`) | Passed with temporary SQLite storage; HTML escaping and request-scoped connection behavior verified. |
| GouveaTech Code Audit | Candidate scan reported 0 findings across 41 files. A later clean-tree `scan --changed` found no changed files to scan. |
| Git authorship/metadata audit | 0 findings for the code candidate; author and committer are Angelo Gouvea using the required GouveaTech identity. No AI coauthor or signature was added. |

These are local results. They do not substitute for remote CI or the MySQL service matrix.

## CI and audit readiness

The checked-in workflow defines ten quality jobs for PHP 8.1–8.5 on Ubuntu and Windows, plus five MySQL 8.4 integration jobs for PHP 8.1–8.5 on Ubuntu. The MySQL jobs require a disposable test database and cannot silently skip their MySQL tests. None of these GitHub Actions jobs has run because the public repository is absent and no remote is configured.

An independent review has not been requested from the reviewer because the mission requires a pushed candidate and completed CI first. The candidate is **not yet ready for independent audit** under the mission's closure criteria.

## Remaining work and disposition

1. Create the public GitHub repository `gouveatech/persistence` with the mission's specified description: “Persistence integration and database migration tools for the GouveaTech PHP Framework, built on the GouveaTech DataLayer.”
2. Add the remote, reconcile its initial state without overwriting remote work, and push `main` normally.
3. Obtain successful results for all 15 defined CI jobs, including real MySQL integration.
4. After CI passes, update this report with the run URL and results in a documentation-only commit, push it normally, and submit the exact code and report SHAs for the focused independent audit.

No stable version, tag, release, Packagist publication, or other framework component was created or changed in this mission.
