# Security Policy

## Supported versions

Security fixes target the latest published stable release (0.2.x). The 0.2.0 release includes the independently audited corrections and regression coverage described in the mission reports.

## Reporting a vulnerability

Do not post exploit details or sensitive information in a public issue. Use GitHub's private vulnerability reporting for this repository when it is available:

https://github.com/gouveatech/persistence/security/advisories/new

Private vulnerability reporting must be enabled in repository settings before the first stable release. If it is unavailable, contact the GouveaTech maintainers through the organization profile and request a private channel.

Please include affected versions, reproduction steps, and impact. Do not include real credentials, customer data, or credential-bearing DSNs.

## Database credentials and diagnostics

Connection configuration objects can contain database usernames and passwords. Do not serialize them, call `var_export()` on them, dump or export them, or include them in logs. PDO exceptions, chained previous exceptions, and stack traces may include connection arguments on PHP 8.1 when exception arguments are enabled. Return only sanitized exception messages to clients and keep detailed diagnostics in a trusted, access-controlled channel.

## Scope

Persistence integrates Core with DataLayer and provides transactions, schema changes, migrations, seeders and factories. It does not provide authentication, authorization, secret storage, automatic HTTP migrations, or row-level tenant isolation. Applications remain responsible for those boundaries.

## What Persistence guarantees

- Schema definitions cannot inject SQL: every identifier is validated and quoted by DataLayer, defaults are quoted by the driver, and foreign-key actions come from a closed list.
- Factories insert through the DataLayer query builder: column names are validated identifiers and values are bound parameters.
- After-commit callbacks never run for work that was rolled back, and a scope never leaks an open transaction into the next one.
- Deadlock retries never repeat a committed transaction; `AfterCommitException` marks work that was committed.

## Consumer responsibilities

- **Migrations and seeders are trusted code.** Never load them from uploads or user-controlled paths, and never run seeders against production data.
- **Tenant isolation.** Selecting a connection (TenantConnectionResolver) does not filter rows; every query must filter by the authorised tenant.
- **Synthetic documents.** `BrazilianFakeData` creates CPF/CNPJ numbers with valid check digits that may belong to real people or companies. Keep them in test databases and never submit them to external services.
- **`FakeData` is not a security random source.** Use `random_bytes()` for tokens and secrets.
- **Side effects belong in `afterCommit()`** when a transaction may be retried; anything done inside the transaction callback can run more than once.
- **Partial DDL on MySQL.** MySQL commits DDL statement by statement; inspect the schema after a failed migration before retrying.

See [THREAT-MODEL.md](THREAT-MODEL.md) for the full analysis.
