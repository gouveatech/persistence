# Notes for coding agents

Rules when generating code with `gouveatech/persistence`:

1. **Get connections and transaction managers from the scope.** Resolve `ConnectionRegistry` or `TransactionManager` inside the work unit; never store them in static or shared state.
2. **Use `TransactionManager` for nested work.** `$transactions->transaction(fn (Connection $db) => ...)` nests through savepoints. Do not call `Connection::transaction()`, `beginTransaction()`, `commit()` or `rollBack()` on a connection the manager is using.
3. **Put side effects in `afterCommit()`.** E-mails, events, cache invalidation and job dispatch go there, so they never run for rolled-back work and never twice after a retry.
4. **Retry only deadlocks, only at the top.** Pass `attempts` (2–5 is typical) to the outermost `transaction()`. Never catch `AfterCommitException` and retry: the data is already committed.
5. **Write migrations with `SchemaBuilder`**, return an anonymous `MigrationInterface`, never open transactions inside a migration, and write `down()` for every `up()`. Use `rollbackBatch()` to undo a deploy.
6. **Respect dialect limits.** On MySQL each DDL statement commits by itself. On SQLite add foreign keys at create time and give new `NOT NULL` columns a default; turn on `PRAGMA foreign_keys = ON` per connection. Drop a foreign key before the index it uses on MySQL.
7. **Factories and seeders are for tests and local data.** Use `FakeData` with a fixed seed for reproducible tests. Never seed production. Never use `FakeData` for secrets.
8. **Synthetic PT-BR documents can be real numbers.** `BrazilianFakeData` output must stay in test databases; never send it to external services.
9. **Tenancy is manual.** Filter every query, and every joined table, by the authorised tenant. Selecting a tenant connection does not filter rows.
10. **Catch by meaning.** `SchemaException`/`UnsupportedSchemaOperationException` (DDL), `MigrationExecutionException`/`MigrationLockException` (migrations), `TransactionStateException`/`TransactionRollbackException` (transaction state), `AfterCommitException` (committed, a callback failed), DataLayer `QueryException` (statement failed).

Minimal recipes:

```php
// nested transaction with a side effect
$transactions->transaction(function (Connection $db) use ($transactions, $data): void {
    $id = $db->table('orders')->insertGetId($data);
    $transactions->afterCommit(static fn () => dispatchOrderCreated($id));
}, attempts: 3);

// migration
return new class implements MigrationInterface {
    public function up(Connection $connection): void
    {
        (new SchemaBuilder($connection))->create('notes', static function (Blueprint $t): void {
            $t->id();
            $t->foreignId('company_id')->index();
            $t->string('body', 500);
            $t->timestamps();
        });
    }

    public function down(Connection $connection): void
    {
        (new SchemaBuilder($connection))->dropIfExists('notes');
    }
};

// test data
$rows = CustomerFactory::new(new FakeData('test-seed'))->count(5)->create($connection);
```

Common mistakes to flag in review: sending e-mail inside the transaction callback, retrying after `AfterCommitException`, migrations that call `$connection->transaction()`, `SchemaBuilder` calls with names from user input, adding a foreign key to an existing SQLite table, seeders wired into production deploys, `FakeData` used for passwords or tokens, generated CPF/CNPJ sent to an external API.
