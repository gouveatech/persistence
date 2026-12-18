# Contributing

## Development setup

1. Install PHP 8.1–8.5 and Composer 2.
2. Enable PDO SQLite for the default test suite.
3. Run composer install from the repository root.
4. Run composer check before proposing a change.
5. Run composer quickstart and composer demo:mvc to execute the synthetic examples.

The MySQL integration tests run when GT_PERSISTENCE_MYSQL_DSN is configured. The database name must end in _test. Set GT_PERSISTENCE_REQUIRE_MYSQL=1 in CI so a missing MySQL configuration fails rather than silently skipping those tests.

## Change guidelines

- Reuse GouveaTech Core, DataLayer, HTTP, MVC, and Multitenant contracts. Do not duplicate a query builder or PDO wrapper.
- Keep connection credentials in environment configuration or a secrets manager.
- Add regression coverage for success and failure paths.
- Use a disposable database and synthetic data only.
- Document MySQL implicit DDL commits and never claim transaction guarantees the driver does not provide.
- Preserve scoped connection ownership and do not add global mutable connection state.
- Do not claim automatic tenant row isolation.
- Keep PHP 8.1 syntax compatibility and verify the CI matrix.
- Keep public documentation in English.

## Pull requests

Describe behavior, compatibility impact, checks run, and remaining limitations. Do not include credentials, customer data, generated vendor files, AI co-authorship, or AI sign-off trailers.

Commits in GouveaTech repositories must use the approved human identity and follow the GouveaTech Git authorship policy.
