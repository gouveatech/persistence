# GT-FRAMEWORK-004-RELEASE — publication checkpoint

**Status: incomplete, blocked on GitHub Release creation and Packagist registration.** The approved code, release documentation, annotated tag, local verification, and CI are ready. This checkpoint does not claim a completed stable publication or public installation.

## Approved candidate and preserved trees

- Approved code candidate: `0b3543a1f84d1192ef3f3a5f8c86427e98ed669b`.
- Independent approval report: `d20de45ad79945a46db5d20162a14b31387b4b12` (`docs/mission/GT-FRAMEWORK-004-REAUDIT-002.md`).
- Documentation preparation commit: `1a4913cd0afece0e1d8f25d94a2b02706248743d`.
- Annotated tag target: `1a4913cd0afece0e1d8f25d94a2b02706248743d`.
- Annotated tag object: `cd27fb554701e49d70c78273b422ed5960a8730e` (`v0.1.0`).
- Tag was pushed normally to `https://github.com/gouveatech/persistence`; it was absent before creation and has not been moved or recreated.

Tree identity against the approved candidate was confirmed before publication:

| Path | Tree/blob SHA | Identical to approved candidate |
|---|---|---|
| `src/` | `fb452fb25b4e081c329075b9e8450f698c19243e` | Yes |
| `tests/` | `97c02073cde7cb4352ab2316826bd5b7382104ee` | Yes |
| `composer.json` | `0697d7b65c9ece36076f55ed9444f8037afe9801` | Yes |
| `composer.lock` | `50e2bea85f6e75babd928160fd3170c1321264b8` | Yes |
| `.github/workflows/ci.yml` | `70a075cb161e91630e0f0c78007b1fd4427b4286` | Yes |
| `examples/` | `9fbe162fd0d2e50e716b9161e899c0a6d2bf69c2` | Yes |

Only `README.md` and `CHANGELOG.md` changed in the preparatory commit. No code, tests, dependency manifests, workflows, or examples changed.

## Documentation and local verification

The README now identifies v0.1.0, the release date, PHP 8.1–8.5 requirements, runtime dependencies, Composer installation, Quick Start, delivered features, and limitations N1–N10. The changelog records the stable release and delivered functionality. Documentation remains in English.

The published Quick Start command, `composer quickstart`, was run before tag creation and passed using in-memory SQLite and synthetic data.

Local PHP 8.5.13 checks passed:

- `composer check`.
- `composer validate --strict`.
- `composer audit` and the locked audit in `composer check`: no advisories.
- PHPUnit: 27 tests, 50 assertions, 8 skips (no local MySQL DSN and platform-specific fixtures unavailable on Windows).
- PHPStan: no errors.
- Quick Start and MVC demo.
- GouveaTech Code Audit: 0 findings across the two changed documentation files.
- Git authorship audit: 0 findings; approved Angelo Gouvea identity; no AI coauthor or signature.

GitHub Actions run [50306337083](https://github.com/gouveatech/persistence/actions/runs/50306337083), on prep commit `1a4913cd0afece0e1d8f25d94a2b02706248743d`, passed **15/15 jobs**, including PHP 8.1–8.5 on Ubuntu and Windows and MySQL 8.4 across all five PHP versions.

## GitHub Release status

No GitHub Release exists yet. The GitHub connector available in this environment provides read-only access to Releases and does not expose a release-creation operation; `gh` CLI is not installed. The tag itself is published, but the release URL and Latest/stable Release settings cannot be verified until the owner creates the Release through GitHub.

Suggested release title: **GouveaTech Persistence v0.1.0**. Use the existing `v0.1.0` tag, mark it as the latest stable release, and leave draft and prerelease unchecked.

### Prepared release notes

GouveaTech Persistence v0.1.0 is the first stable release of the persistence integration for the GouveaTech PHP Framework.

Highlights:

- Core service provider with lazy DataLayer connection creation and per-work-unit connection registries.
- MySQL and SQLite migration discovery, history, SHA-256 checksums, migration locks, and highest-version rollback.
- Optional explicit tenant-to-connection mapping through GouveaTech Multitenant; no automatic row filtering.
- Synthetic Quick Start and MVC integration examples.
- PHP 8.1–8.5 support; MIT license.

Requirements: PHP `>=8.1 <8.6`, GouveaTech Core `^0.1.0`, GouveaTech DataLayer `^0.1.0`, PDO, and a PDO driver for the selected database.

Install with Composer:

```sh
composer require gouveatech/persistence:0.1.0
```

See the README for migration, security, tenancy, and N1–N10 limitations. MySQL DDL may partially commit; inspect and reconcile the database before retrying a failed migration.

## Packagist and public installation status

An anonymous public metadata request to `https://repo.packagist.org/packages/gouveatech/persistence.json` returned HTTP 404 both before and after the tag push. No Packagist version or automatic update configuration exists yet. The public install command `composer require gouveatech/persistence:0.1.0` cannot succeed until the repository is registered.

The mission explicitly directs the owner to submit the repository manually when required. Submit `https://github.com/gouveatech/persistence` at [Packagist package submission](https://packagist.org/packages/submit), and enable/configure the GitHub update hook if offered. No credentials were requested or used for this step.

Since Packagist has no package entry, an independent Packagist-only consumer install and the requested public integration checks have not been run. No path repository, local copy, symlink, or production database was used.

## Remaining steps

1. Create the GitHub Release using the already-published `v0.1.0` tag and prepared English notes above.
2. Register `gouveatech/persistence` manually on Packagist and configure automatic GitHub updates.
3. Verify Packagist recognizes v0.1.0, then install it in a clean temporary consumer using only Packagist and run the requested integration checks.
4. Update this report with the release URL, Packagist version/source/dist evidence, public consumer results, report commit SHA, and CI result.

At this checkpoint, `main` matched `origin/main`, the worktree was clean, no release or Packagist package existed, and no release tag had been changed after publication.
