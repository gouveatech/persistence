# Changelog

All notable changes to this project are documented here.

## Unreleased

- Add a Core service provider with lazy DataLayer connection creation and per-work-unit connection registries.
- Add explicit MySQL and SQLite migration discovery, execution history, SHA-256 integrity checks, migration locks, and a last-migration rollback API.
- Add an optional explicit tenant-to-connection adapter for GouveaTech Multitenant without automatic row filtering.
- Add synthetic integration examples, tests, and a PHP 8.1–8.5 Ubuntu/Windows CI matrix with MySQL service coverage.

No stable version has been published. This candidate is awaiting independent review.
