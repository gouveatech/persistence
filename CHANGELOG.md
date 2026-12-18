# Changelog

All notable changes to this project are documented here.

## 0.1.0 — 2026-12-18

- First stable public release of GouveaTech Persistence.
- Add a Core service provider with lazy DataLayer connection creation and per-work-unit connection registries.
- Add explicit MySQL and SQLite migration discovery, execution history, SHA-256 integrity checks, migration locks, and a highest-version rollback API.
- Add an optional explicit tenant-to-connection adapter for GouveaTech Multitenant without automatic row filtering.
- Handle literal glob metacharacters in migration directory paths while preserving deterministic ordering and path/symlink checks.
- Make rollback ordering independent of database collation and add SQLite and MySQL collation regressions.
- Include synthetic integration examples and CI for PHP 8.1–8.5 on Ubuntu and Windows, with MySQL 8.4 coverage.
- Document installation, security boundaries, migration semantics, and known limitations N1–N10.
