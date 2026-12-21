# Threat model

Scope: `gouveatech/persistence` inside a GouveaTech application: scoped connections, transactions, schema changes, migrations, seeders and factories. The query layer itself is covered by DataLayer's threat model; this document lists what Persistence adds.

## Assets

- Database contents, including other tenants' rows in shared schemas.
- Schema integrity and migration history.
- Database credentials held in connection configuration.
- Side effects triggered by committed work (e-mails, events, jobs).

## Threats and mitigations

| # | Threat | Mitigation | Residual risk / consumer responsibility |
|---|---|---|---|
| P1 | SQL injection through schema definitions (table, column, index, foreign-key names, defaults) | Identifiers validated and quoted by DataLayer, dotted names refused, defaults quoted by the driver, types/actions from closed lists; hostile names tested on every dialect. | Raw SQL in migrations is trusted code. |
| P2 | SQL injection through factory data | Rows inserted with the query builder: validated column names, bound values, scalar-only values. | Do not build factory input from requests. |
| P3 | Malicious migration or seeder code | Files are only loaded from the configured directory; documented as trusted code. | Never load migrations or seeders from uploads or user paths. |
| P4 | Side effects for work that was rolled back (e-mail sent, job queued, order never saved) | `afterCommit()` runs only after the outermost commit; callbacks of rolled-back levels and of failed retry attempts are discarded. | Side effects performed directly inside the callback are not protected. |
| P5 | Duplicate side effects after a retry | Retries discard the failed attempt's callbacks; `AfterCommitException` marks committed work so it is not retried. | The application must not retry on `AfterCommitException`. |
| P6 | Partial commit after a deadlock inside a savepoint (MySQL rolls the whole transaction back) | Deadlocks inside savepoints make the transaction rollback-only; the outer level fails or retries. | None known. |
| P7 | Transaction state confusion (manual commits, unmanaged transactions) | Unmanaged transactions are detected before begin and before commit. | Mixing raw `beginTransaction()` with the manager is unsupported. |
| P8 | Transaction or lock leaking into the next request | Registry `close()` rolls back and discards callbacks at scope end. | Long-running work units hold their locks until they end. |
| P9 | Concurrent migration runs corrupting schema or history | Dialect advisory locks / `BEGIN IMMEDIATE`; tested with two processes per database. | MySQL lock is server-wide (serialises unrelated schemas). |
| P10 | Half-applied migrations | PostgreSQL: migration + history row atomic; SQLite: whole run atomic. | MySQL commits DDL implicitly: inspect and reconcile before retrying (N1). |
| P11 | Seeding production by mistake | Documented; seeders run in one transaction so a failure leaves nothing. | The runner cannot detect a production database. |
| P12 | Synthetic CPF/CNPJ matching real people or companies | Documented in code and README; e-mails use the reserved `example.test` domain. | Never send generated documents to external services or present them as real. |
| P13 | Predictable "random" values used as secrets | `FakeData` documented as deterministic and not secure. | Use `random_bytes()` for secrets. |
| P14 | Cross-tenant access | None automatic. TenantConnectionResolver only selects a connection. | Every query must filter by the authorised tenant. |
| P15 | Credential disclosure | DataLayer generic messages; documented: do not dump or log configuration objects or previous exceptions (N6, N7). | Logging configuration is an application decision. |

## Non-goals

Persistence does not implement authentication, authorisation, tenant row filtering, encryption, backups, online schema migration, or automatic repair of partially applied MySQL migrations.
