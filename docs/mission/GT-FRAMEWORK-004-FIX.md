# GT-FRAMEWORK-004-FIX — Persistence blocker corrections

**Status:** corrected candidate pushed to `main`; the complete CI matrix passed. Ready for focused re-audit of B1, B2, and their regressions.

## Candidate and commits

- Original audited code: `d5734106e0db044f1d3545f7ce07b4ccc13b5f12`.
- Independent audit report: `docs/mission/GT-FRAMEWORK-004-REAUDIT.md`, commit `433e231524b0050c4ee7e8010f23439e470dc0ad`.
- Corrected code candidate: `0b3543a1f84d1192ef3f3a5f8c86427e98ed669b` (`fix: correct migration discovery and rollback ordering`).
- Branch: `main`; pushed normally to `https://github.com/gouveatech/persistence`.
- The mission report is published separately in a documentation-only commit following this candidate.

## Changes in the code candidate

| File | Change |
|---|---|
| `src/Migration/MigrationDiscoverer.php` | Replaced glob-based enumeration with `FilesystemIterator`; filters PHP files, sorts paths deterministically before loading, and wraps iterator/read failures as `MigrationDiscoveryException`. Existing filename/date/path/symlink checks remain in place. |
| `src/Migration/MigrationRunner.php` | Sorts applied migration IDs in PHP with `ksort($applied, SORT_STRING)` before selecting the highest ID. The public API is unchanged. |
| `tests/MigrationDiscovererTest.php` | Added directory-name metacharacter, empty directory, invalid path, inaccessible directory where available, and Linux symlink regressions. |
| `tests/MigrationRunnerTest.php` | Added SQLite rollback ordering regression for `a1` and `a_`. |
| `tests/MySqlMigrationTest.php` | Added a MySQL `utf8mb4_unicode_ci` regression that checks application order, database collation order, rollback return ID, executed `down()`, and the migration that remains applied. |
| `README.md` | Clarifies anonymous migration classes and rollback semantics; documents N1–N10 and recovery/security boundaries. |
| `SECURITY.md` | Adds explicit guidance against exporting connection credentials or exposing chained PDO exceptions and traces. |
| `CHANGELOG.md` | Records the blocker fixes, regressions, and documentation changes. |

No Core, HTTP, MVC, DataLayer, Multitenant, or other repository was changed. No new dependency or public API was added.

## B1 — discovery with glob metacharacters

Before the source fix, the new regression was run on the original implementation using PHP 8.5.13 on Windows:

```text
vendor/bin/phpunit --configuration phpunit.xml.dist --filter MigrationDiscovererTest
Tests: 6, Assertions: 5, Skipped: 2, Failures: 1
```

The bracket-path assertion expected `20261218060101_create_probe` from `releases[1]/migrations` and received an empty list, reproducing B1. After the fix, the same class passed locally: 7 tests, 5 assertions, 3 platform-dependent skips. The Linux CI executes the wildcard-name, unreadable-directory, and symbolic-link cases where those fixtures are available. The existing invalid-filename validation remains covered.

## B2 — rollback order independent of database collation

The original failure was independently reproduced and recorded in the referenced audit: on MariaDB 10.4.32 with `utf8mb4_unicode_ci`, migration IDs ending in `a1` and `a_` were applied in PHP order (`a1`, then `a_`), while SQL returned them in the opposite order. The original `rollbackLast()` selected and ran `down()` for `a1` instead of `a_`.

The new MySQL regression creates the history table with that collation, verifies the database ordering, verifies the PHP migration application order, then asserts that rollback returns and removes `a_` while `a1` remains in both the event table and migration history. A matching SQLite test verifies the same rollback contract without regressing SQLite.

This workstation had no configured MySQL test DSN, so the new MySQL regression was skipped locally; the original behavior's baseline evidence is the independent auditor's real database reproduction above. The corrected regression ran in all five MySQL 8.4 CI jobs and passed in each.

## N1–N10 documentation status

- **N1:** MySQL DDL may partially commit; inspect and reconcile schema/data before retrying. No recovery marker or automatic repair is implemented.
- **N2:** Migration files must return anonymous instances; repeated `require` of named migration classes can cause fatal redeclaration.
- **N3:** Discovery loads trusted PHP files while validating names; an earlier valid file may be loaded before a later invalid name is rejected. Pre-validating all names is deferred.
- **N4:** `rollbackLast()` selects the highest applied migration ID in PHP string order, not the last wall-clock execution.
- **N5:** MySQL advisory lock scope is server-wide; schemas on one server serialize.
- **N6:** Connection configuration/provider/factory objects may contain secrets and must not be serialized, exported, dumped, or logged.
- **N7:** Previous PDO exceptions and traces can contain credentials in connection arguments, including on PHP 8.1 with exception arguments enabled; expose only sanitized messages.
- **N8:** `RELEASE_LOCK` failure can surface as `MigrationLockException` above an active migration failure; exception-chain details remain private.
- **N9:** This fix adds metacharacter, MySQL collation, SQLite rollback, and Linux symlink coverage. Adversarial traversal and separate-process concurrency tests remain future coverage.
- **N10:** A batch failure reports the failing migration but does not list earlier migrations already recorded as applied; inspect the history before retrying.

## Verification

Local checks on PHP 8.5.13, Windows:

| Check | Result |
|---|---|
| `composer check` | Passed, including strict metadata validation, lint, PHPUnit, PHPStan, Composer audit, Quick Start, and MVC demo. |
| `composer validate --strict` | Passed. |
| `composer audit --locked` | No advisories. |
| PHPUnit | 27 tests, 50 assertions passed; 8 skipped (no local MySQL DSN and platform-specific fixtures unavailable on Windows). |
| PHPStan | No errors. |
| Quick Start | Passed with synthetic SQLite data and migration/CRUD/transaction flow. |
| MVC demo | Passed; HTML escaping and scoped connection output verified. |
| GouveaTech Code Audit `scan --changed` | 0 findings across 8 changed files. |
| Git authorship/metadata audit | 0 findings for the candidate commit; required Angelo Gouvea identity; no AI coauthor or signature. |

GitHub Actions run [50300688290](https://github.com/gouveatech/persistence/actions/runs/50300688290), on candidate `0b3543a1f84d1192ef3f3a5f8c86427e98ed669b`: **15/15 jobs passed**. This includes PHP 8.1–8.5 on Ubuntu and Windows, plus real MySQL 8.4 migration tests on Ubuntu for each PHP version.

## Remaining limits

The local workstation could not execute MySQL integration tests because `GT_PERSISTENCE_MYSQL_DSN` is unset. The MySQL 8.4 CI matrix did execute the new collation regression. Separate-process contention and adversarial traversal coverage remain future test work; the documented contracts and existing path checks remain unchanged. No tag, GitHub Release, Packagist publication, production database change, or stable version was created.
