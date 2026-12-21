<?php

declare(strict_types=1);

namespace GouveaTech\Persistence\Schema;

use GouveaTech\DataLayer\Connection;
use GouveaTech\DataLayer\Dialect;
use GouveaTech\Persistence\Exception\UnsupportedSchemaOperationException;

/**
 * Catalog queries with bound names: the current database (MySQL), the current schema (PostgreSQL) or the main
 * database (SQLite). Names are compared exactly as stored by the server.
 *
 * @internal Use SchemaBuilder::hasTable() and SchemaBuilder::hasColumn().
 */
final class SchemaInspector
{
    public function __construct(private readonly Connection $connection)
    {
    }

    public function hasTable(string $table): bool
    {
        $this->connection->quoteIdentifier($table);

        return match ($this->dialect()) {
            Dialect::MySql => $this->exists('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$table]),
            Dialect::PostgreSql => $this->exists('SELECT 1 FROM information_schema.tables WHERE table_schema = current_schema() AND table_name = ?', [$table]),
            Dialect::Sqlite => $this->exists("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = ?", [$table]),
        };
    }

    public function hasColumn(string $table, string $column): bool
    {
        $this->connection->quoteIdentifier($table);
        $this->connection->quoteIdentifier($column);

        return match ($this->dialect()) {
            Dialect::MySql => $this->exists('SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?', [$table, $column]),
            Dialect::PostgreSql => $this->exists('SELECT 1 FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = ? AND column_name = ?', [$table, $column]),
            Dialect::Sqlite => $this->exists('SELECT 1 FROM pragma_table_info(?) WHERE name = ?', [$table, $column]),
        };
    }

    public function dialect(): Dialect
    {
        $dialect = $this->connection->dialect();
        if ($dialect === null) {
            throw new UnsupportedSchemaOperationException('Schema operations support MySQL, PostgreSQL and SQLite only.');
        }

        return $dialect;
    }

    /** @param list<string> $parameters */
    private function exists(string $sql, array $parameters): bool
    {
        return $this->connection->scalar($sql . ' LIMIT 1', $parameters) !== null;
    }
}
