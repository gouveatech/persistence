# GT-FRAMEWORK-017 — Persistence v0.2.0 Release Final

**Retomada:** DataLayer `v0.2.0` and Persistence `v0.2.0` are public and installed from Packagist; both source/dist pairs match their annotated tag targets. Release workflows and CI are green. Decisions: Persistence depends on stable DataLayer `^0.2.0`; no tag was moved. Next: update the consolidated inventory and close governance reservations.

Date: 2026-12-21. Agent: Capivara (Codex). Package: `gouveatech/persistence`.

## Release identity

- Independently audited functional candidate: `04f28f48c58722a0d9bc8a0b787b22ea6e6ddabe`.
- Release commit: `01ccbd14e54e2e8310a1b4a9c6445f89e20b6a17`.
- Annotated tag: [`v0.2.0`](https://github.com/gouveatech/persistence/tree/v0.2.0), tag object `1e38498782cd254d1c5e7ff28970321cafab7fa9`, target commit `01ccbd14e54e2e8310a1b4a9c6445f89e20b6a17`.
- GitHub Release: [gouveatech/persistence v0.2.0](https://github.com/gouveatech/persistence/releases/tag/v0.2.0). Created by the repository Actions workflow using `GITHUB_TOKEN`; run [50898131465](https://github.com/gouveatech/persistence/actions/runs/50898131465) succeeded.
- DataLayer prerequisite: [gouveatech/datalayer v0.2.0](https://github.com/gouveatech/datalayer/releases/tag/v0.2.0), target `32162e3e808d249f09ada1f1ca658eb6b0fcc5d5`.

## Stable dependency and distribution

- Removed the temporary DataLayer VCS repository and the `@dev` stability override from `composer.json` and the consumer-check. Removed Persistence's temporary `dev-main` branch alias. The package manifest now requires `gouveatech/datalayer:^0.2.0` with `minimum-stability: stable`.
- Updated `composer.lock`; DataLayer resolves as stable `v0.2.0`, with no DataLayer stability flag. The lock file remains excluded from the package ZIP by `.gitattributes`.
- Packagist indexes stable `v0.2.0`. Public source and ZIP dist both reference `01ccbd14e54e2e8310a1b4a9c6445f89e20b6a17`, matching the annotated tag target. DataLayer source and ZIP dist both reference `32162e3e808d249f09ada1f1ca658eb6b0fcc5d5`.
- Updated README installation instructions, changelog release date and supported-version security policy.

## Quality and CI

- Local `composer check`: Composer strict valid; lint passed for 69 PHP files; PHPUnit **78 tests, 9,854 assertions**; PHPStan maximum level clean; Composer audit had no advisories; integration, MVC and data demos passed. Twenty database-specific tests were skipped locally because no local MySQL/PostgreSQL service was used.
- Local committed-archive consumer check: **3/3** distributed examples passed (`data`, `integration`, `mvc`) with stable Packagist dependencies and no VCS repository.
- Public Packagist consumer: installed with `composer require gouveatech/persistence:0.2.0`; no path/VCS repositories, aliases or development stability were configured. `composer validate --strict` passed, `composer audit --locked` found no advisories, PSR-4 autoload checks passed and all **3/3** installed examples ran.
- Public consumer lock metadata: Persistence `v0.2.0` source/dist `01ccbd14e54e2e8310a1b4a9c6445f89e20b6a17`, dist type ZIP; DataLayer `v0.2.0` source/dist `32162e3e808d249f09ada1f1ca658eb6b0fcc5d5`, dist type ZIP. Core, BrazilianData, HTTP and MVC resolved to stable releases.
- CI for the preparation commit, run [50897241973](https://github.com/gouveatech/persistence/actions/runs/50897241973): **18/18 jobs passed**. CI after the tag push, run [50898131463](https://github.com/gouveatech/persistence/actions/runs/50898131463): **18/18 jobs passed**. Both cover PHP 8.1–8.5 on Ubuntu/Windows, Composer consumers, Code Audit/git-meta, and real MySQL 8.4/PostgreSQL 17 integration.
- Code Audit `scan --changed` and `git-meta` reported 0 findings.

## Scope and limitations

The audited `FakeData::float()` overflow correction remains covered by regression tests. No production application or database was changed. SQLite refuses schema operations it cannot safely perform; MySQL DDL may be partially applied because MySQL commits DDL implicitly. Tenant row filtering remains the application's responsibility; selecting a tenant connection does not filter records.

The Composer lock metadata for the stable DataLayer dependency may retain its upstream `extra.branch-alias` metadata, but the resolved package is `v0.2.0` with no stability flag. `composer.lock` is excluded from the distributed ZIP, and Persistence's distributed `composer.json` contains no VCS repository, `@dev` constraint or branch alias.
