<?php

declare(strict_types=1);

namespace GouveaTech\Persistence\Schema;

use Closure;
use GouveaTech\DataLayer\Connection;
use GouveaTech\Persistence\Exception\SchemaException;
use Throwable;

/**
 * Portable DDL for MySQL 8, PostgreSQL and SQLite. Each method compiles the change, runs the statements in order
 * and returns them. On MySQL every DDL statement commits implicitly, so a failure part-way leaves the earlier
 * statements applied; PostgreSQL and SQLite run DDL transactionally when you wrap the call in a transaction
 * (migrations on those databases already do).
 */
final class SchemaBuilder
{
    private readonly Grammar $grammar;

    private readonly SchemaInspector $inspector;

    public function __construct(private readonly Connection $connection)
    {
        $this->inspector = new SchemaInspector($connection);
        $this->grammar = new Grammar($connection, $this->inspector->dialect());
    }

    /**
     * @param Closure(Blueprint): mixed $definition
     * @return list<string> the executed statements
     */
    public function create(string $table, Closure $definition): array
    {
        return $this->run($this->createStatements($table, $definition));
    }

    /**
     * @param Closure(Blueprint): mixed $changes
     * @return list<string> the executed statements
     */
    public function table(string $table, Closure $changes): array
    {
        return $this->run($this->alterStatements($table, $changes));
    }

    /**
     * The statements create() would run, without running them.
     *
     * @param Closure(Blueprint): mixed $definition
     * @return list<string>
     */
    public function createStatements(string $table, Closure $definition): array
    {
        $blueprint = new Blueprint($table, true);
        $definition($blueprint);

        return $this->grammar->create($blueprint);
    }

    /**
     * The statements table() would run, without running them.
     *
     * @param Closure(Blueprint): mixed $changes
     * @return list<string>
     */
    public function alterStatements(string $table, Closure $changes): array
    {
        $blueprint = new Blueprint($table, false);
        $changes($blueprint);

        return $this->grammar->alter($blueprint);
    }

    public function drop(string $table): void
    {
        $this->run([$this->grammar->drop($table, false)]);
    }

    public function dropIfExists(string $table): void
    {
        $this->run([$this->grammar->drop($table, true)]);
    }

    public function rename(string $from, string $to): void
    {
        $this->run([$this->grammar->rename($from, $to)]);
    }

    public function hasTable(string $table): bool
    {
        return $this->inspector->hasTable($table);
    }

    public function hasColumn(string $table, string $column): bool
    {
        return $this->inspector->hasColumn($table, $column);
    }

    /**
     * @param list<string> $statements
     * @return list<string>
     */
    private function run(array $statements): array
    {
        foreach ($statements as $index => $statement) {
            try {
                $this->connection->executeStatement($statement);
            } catch (Throwable $failure) {
                throw new SchemaException(
                    sprintf('Schema statement %d of %d failed; earlier statements may already be applied.', $index + 1, count($statements)),
                    0,
                    $failure,
                );
            }
        }

        return $statements;
    }
}
