# GT-FRAMEWORK-004-RELEASE — Persistence v0.1.0

**Status: complete.** GitHub release, Packagist publication, automatic package refresh, independent public installation, and integration checks are verified.

Date: 2026-12-18

## Approved code and release identity

- Approved code candidate: `0b3543a1f84d1192ef3f3a5f8c86427e98ed669b`.
- Independent approval report commit: `d20de45ad79945a46db5d20162a14b31387b4b12`.
- Release documentation commit: `1a4913cd0afece0e1d8f25d94a2b02706248743d`.
- Annotated `v0.1.0` tag object: `cd27fb554701e49d70c78273b422ed5960a8730e`.
- Tag target and approved publication commit: `1a4913cd0afece0e1d8f25d94a2b02706248743d`.
- The tag was not moved or recreated. Its GitHub ref resolves to the same annotated tag object and target commit.

The release preparation commit changed only `README.md` and `CHANGELOG.md`. These approved candidate paths are byte-for-byte unchanged at the release tag:

| Path | Approved candidate SHA | `v0.1.0` SHA | Identity |
|---|---|---|---|
| `src/` | `fb452fb25b4e081c329075b9e8450f698c19243e` | `fb452fb25b4e081c329075b9e8450f698c19243e` | Identical |
| `tests/` | `97c02073cde7cb4352ab2316826bd5b7382104ee` | `97c02073cde7cb4352ab2316826bd5b7382104ee` | Identical |
| `composer.json` | `0697d7b65c9ece0e1d8f55ed9444f8037afe9801` | `0697d7b65c9ece0e1d8f55ed9444f8037afe9801` | Identical |
| `composer.lock` | `50e2bea85f6e75babd928160fd3170c1321264b8` | `50e2bea85f6e75babd928160fd3170c1321264b8` | Identical |
| `.github/workflows/ci.yml` | `70a075cb161e91630e0f0c78007b1fd4427b4286` | `70a075cb161e91630e0f0c78007b1fd4427b4286` | Identical |
| `examples/` | `9fbe162fd0d2e50e716b9161e899c0a6d2bf69c2` | `9fbe162fd0d2e50e716b9161e899c0a6d2bf69c2` | Identical |

The release report is the only file changed in this closeout.

## GitHub Release

The [GitHub Release v0.1.0](https://github.com/gouveatech/persistence/releases/tag/v0.1.0) is published as **GouveaTech Persistence v0.1.0**. GitHub’s `/releases/latest` endpoint resolves to this release. It is stable, not a draft, and not a prerelease.

## Packagist publication and metadata

The public package is [gouveatech/persistence](https://packagist.org/packages/gouveatech/persistence), and Packagist indexes `v0.1.0`.

The public [Packagist metadata](https://repo.packagist.org/p2/gouveatech/persistence.json) reports:

- License: MIT.
- PHP: `>=8.1 <8.6`.
- Runtime dependencies: `gouveatech/core:^0.1.0` and `gouveatech/datalayer:^0.1.0`.
- Source: `https://github.com/gouveatech/persistence.git`, reference `1a4913cd0afece0e1d8f25d94a2b02706248743d`.
- Dist: GitHub zipball, reference `1a4913cd0afece0e1d8f25d94a2b02706248743d`.

The source and dist references both match the annotated tag target. Before the documentary push, Packagist’s `dev-main` reference was `364532804e840dc957c61708016185ef9e28125e`. After the normal push of report commit `d77c7480525abb119d984a6eb354970a47d86739`, Packagist’s public package metadata advanced `dev-main` to that commit at `2026-12-18T11:08:38-03:00`. This confirms that the GitHub push automatically refreshed the Packagist package.

## Public consumer installation

Created an isolated consumer at `C:\Users\User\AppData\Local\Temp\gouveatech-persistence-public-0.1.0-20261218`. The directory owner SID matched the process SID before creation. Composer used a fresh, isolated home and cache; the consumer had no repository overrides, and global Composer configuration had no custom repositories.

Executed the requested command:

```sh
composer require gouveatech/persistence:0.1.0
```

Composer downloaded and installed `gouveatech/persistence v0.1.0`, `gouveatech/core v0.1.0`, `gouveatech/datalayer v0.1.0`, and `psr/container 2.0.2` from Packagist. The generated lock entry for Persistence records GitHub source and dist references equal to the tag target. No path repository, symlink, local package copy, or development dependency substituted for Persistence.

For the MVC check, the same consumer installed `gouveatech/http:0.1.0` and `gouveatech/mvc:0.1.0` from Packagist. No local repository was used. Composer reported no security advisories for the installed dependency set.

## Public package integration checks

Ran `public-install-integration.php` from the isolated consumer, loading all framework packages from its Composer `vendor/` directory. The harness used synthetic records and in-memory or disposable SQLite databases only. It passed checks for:

- PSR-4 autoloading of the installed Persistence classes.
- Core boot and Persistence service-provider registration.
- Default connection resolution and connection caching within a work unit.
- Separate connection registries across work units, with a closed registry rejected after scope shutdown.
- Published migration application, idempotent reapplication, migration history, and 64-character SHA-256 checksum.
- `rollbackLast()`, removal of the migrated table, and safe reapplication.
- DataLayer CRUD and transaction commit.
- Migration discovery under a directory containing `releases[1]`, deterministic ordering for the same timestamp with `a1` and `a_` suffixes, correct rollback selection, and preservation of the lower migration.
- Acceptance of an empty migration directory and typed rejection of a missing directory.
- HTTP/MVC route integration using the installed example controller and view; the request returned HTTP 200 and escaped database content.

The published Quick Start command `composer quickstart` passed before tag creation using in-memory SQLite and synthetic data. The public consumer harness repeated those migration, DataLayer, and Core operations against the Packagist-installed package. The public consumer checks ran on PHP 8.5.13 for Windows; MySQL was not used in this isolated consumer.

## Quality and CI

Before tag creation, the release candidate passed `composer check`, `composer validate --strict`, `composer audit --locked`, PHPUnit, PHPStan, the Quick Start, and the MVC demo. PHPUnit reported 27 tests and 50 assertions; 8 tests were skipped because a local MySQL DSN and Linux-only fixtures were unavailable. PHPStan reported no errors, and Composer reported no advisories. The release documentation Code Audit and Git authorship audit had no findings.

GitHub Actions run [50306337083](https://github.com/gouveatech/persistence/actions/runs/50306337083), for release preparation commit `1a4913cd0afece0e1d8f25d94a2b02706248743d`, completed **15/15 jobs successfully**. This included PHP 8.1–8.5 on Ubuntu and Windows, plus MySQL 8.4 integration on PHP 8.1–8.5.

GitHub Actions run [50312117777](https://github.com/gouveatech/persistence/actions/runs/50312117777), for the first documentary closeout commit `d77c7480525abb119d984a6eb354970a47d86739`, also completed **15/15 jobs successfully**.

GitHub Actions run [50312762398](https://github.com/gouveatech/persistence/actions/runs/50312762398), for report commit `1cbf6ab5fc55ccc36bbb3d50d33e1aa8456d044b`, completed **15/15 jobs successfully**.

The public Composer invocation emitted a notice that the installed Composer executable was outdated. Installation still completed successfully, the correct locked package was downloaded, and the dependency audit reported no advisories. No global Composer update was made.

## Limitations and closeout status

The release documentation records the known migration limitations N1–N10, including partial MySQL DDL failure and reconciliation, anonymous migration instances, validation order, highest-version rollback semantics, server-wide MySQL lock scope, protection of connection credentials and exception diagnostics, lock-release error reporting, test-coverage boundaries, and batch failure reporting.

The release is stable and available from GitHub and Packagist. The tag and its source/dist references remain fixed at the approved release documentation commit. The public Packagist installation and SQLite/Core/DataLayer/HTTP/MVC integration checks passed. The automatic update was verified when Packagist advanced `dev-main` after the normal GitHub push. The working branch was synchronized with `origin/main` before this final report amendment; this amendment contains documentation only.
