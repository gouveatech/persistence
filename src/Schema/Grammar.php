<?php

declare(strict_types=1);

namespace GouveaTech\Persistence\Schema;

use GouveaTech\DataLayer\Connection;
use GouveaTech\DataLayer\Dialect;
use GouveaTech\Persistence\Exception\SchemaException;
use GouveaTech\Persistence\Exception\UnsupportedSchemaOperationException;

/**
 * Compiles a Blueprint into DDL for the connection's dialect. Every identifier goes through
 * Connection::quoteIdentifier() and every default through Connection::quoteValue(); no other text is emitted.
 *
 * @internal Use SchemaBuilder.
 */
final class Grammar
{
    public function __construct(private readonly Connection $connection, private readonly Dialect $dialect)
    {
    }

    /** @return list<string> */
    public function create(Blueprint $blueprint): array
    {
        if ($blueprint->columns() === []) {
            throw new SchemaException('A table needs at least one column.');
        }

        $definitions = [];
        $hasIdentity = false;
        foreach ($blueprint->columns() as $column) {
            $hasIdentity = $hasIdentity || $column->type === ColumnType::Id;
            $definitions[] = $this->column($column);
        }

        $primary = $blueprint->primaryKey();
        if ($primary !== null) {
            if ($hasIdentity) {
                throw new SchemaException('A table cannot combine id() with a composite primary key.');
            }
            $definitions[] = 'PRIMARY KEY (' . $this->columnList($primary) . ')';
        }

        foreach ($blueprint->foreignKeys() as $foreign) {
            $definitions[] = $this->foreignKey($foreign);
        }

        $sql = 'CREATE TABLE ' . $this->id($blueprint->table) . ' (' . implode(', ', $definitions) . ')';
        if ($this->dialect === Dialect::MySql) {
            $sql .= ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';
        }

        return array_merge([$sql], $this->indexStatements($blueprint));
    }

    /** @return list<string> */
    public function alter(Blueprint $blueprint): array
    {
        $table = $this->id($blueprint->table);
        $statements = [];

        foreach ($blueprint->columns() as $column) {
            if ($this->dialect === Dialect::Sqlite && $column->usesCurrentTimestamp()) {
                throw new UnsupportedSchemaOperationException('SQLite cannot add a CURRENT_TIMESTAMP default to an existing table: it fails as soon as the table has rows.');
            }
            if ($this->dialect === Dialect::Sqlite && !$column->isNullable() && !$column->hasDefault()) {
                throw new UnsupportedSchemaOperationException('SQLite can only add a NOT NULL column that has a default value.');
            }
            $statements[] = 'ALTER TABLE ' . $table . ' ADD COLUMN ' . $this->column($column);
        }

        foreach ($blueprint->changes() as $change) {
            $statements[] = match ($change['kind']) {
                'dropColumn' => 'ALTER TABLE ' . $table . ' DROP COLUMN ' . $this->id($change['name']),
                'renameColumn' => 'ALTER TABLE ' . $table . ' RENAME COLUMN ' . $this->id($change['from']) . ' TO ' . $this->id($change['to']),
                'dropIndex' => $this->dialect === Dialect::MySql
                    ? 'DROP INDEX ' . $this->id($change['name']) . ' ON ' . $table
                    : 'DROP INDEX ' . $this->id($change['name']),
                'dropForeign' => match ($this->dialect) {
                    Dialect::MySql => 'ALTER TABLE ' . $table . ' DROP FOREIGN KEY ' . $this->id($change['name']),
                    Dialect::PostgreSql => 'ALTER TABLE ' . $table . ' DROP CONSTRAINT ' . $this->id($change['name']),
                    Dialect::Sqlite => throw new UnsupportedSchemaOperationException('SQLite cannot drop a foreign key from an existing table; rebuild the table in a migration.'),
                },
            };
        }

        foreach ($blueprint->foreignKeys() as $foreign) {
            if ($this->dialect === Dialect::Sqlite) {
                throw new UnsupportedSchemaOperationException('SQLite cannot add a foreign key to an existing table; declare it when the table is created.');
            }
            $statements[] = 'ALTER TABLE ' . $table . ' ADD ' . $this->foreignKey($foreign);
        }

        return array_merge($statements, $this->indexStatements($blueprint));
    }

    public function drop(string $table, bool $ifExists): string
    {
        return 'DROP TABLE ' . ($ifExists ? 'IF EXISTS ' : '') . $this->id($table);
    }

    public function rename(string $from, string $to): string
    {
        return $this->dialect === Dialect::MySql
            ? 'RENAME TABLE ' . $this->id($from) . ' TO ' . $this->id($to)
            : 'ALTER TABLE ' . $this->id($from) . ' RENAME TO ' . $this->id($to);
    }

    private function column(ColumnDefinition $column): string
    {
        $name = $this->id($column->name);
        if ($column->type === ColumnType::Id) {
            return $name . ' ' . match ($this->dialect) {
                Dialect::MySql => 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY',
                Dialect::PostgreSql => 'BIGINT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY',
                Dialect::Sqlite => 'INTEGER PRIMARY KEY AUTOINCREMENT',
            };
        }

        $sql = $name . ' ' . $this->type($column);
        if ($column->isUnsigned() && $this->dialect === Dialect::MySql && $column->type !== ColumnType::ForeignId) {
            $sql .= ' UNSIGNED';
        }
        $sql .= $column->isNullable() ? ' NULL' : ' NOT NULL';

        if ($column->usesCurrentTimestamp()) {
            $sql .= ' DEFAULT CURRENT_TIMESTAMP';
        } elseif ($column->hasDefault()) {
            $default = $column->defaultValue();
            if ($default === null && !$column->isNullable()) {
                throw new SchemaException('A NULL default requires a nullable column.');
            }
            $sql .= ' DEFAULT ' . $this->connection->quoteValue($default);
        }

        $checks = [];
        if ($column->isUnsigned() && $this->dialect !== Dialect::MySql) {
            $checks[] = $name . ' >= 0';
        }
        if ($column->type === ColumnType::Boolean && $this->dialect === Dialect::Sqlite) {
            $checks[] = $name . ' IN (0, 1)';
        }
        if ($checks !== []) {
            $sql .= ' CHECK (' . implode(' AND ', $checks) . ')';
        }

        return $sql;
    }

    private function type(ColumnDefinition $column): string
    {
        $mysql = $this->dialect === Dialect::MySql;
        $pgsql = $this->dialect === Dialect::PostgreSql;

        return match ($column->type) {
            ColumnType::Id => throw new SchemaException('Identity columns are compiled separately.'),
            ColumnType::ForeignId => $mysql ? 'BIGINT UNSIGNED' : ($pgsql ? 'BIGINT' : 'INTEGER'),
            ColumnType::SmallInteger => $mysql || $pgsql ? 'SMALLINT' : 'INTEGER',
            ColumnType::Integer => $mysql ? 'INT' : 'INTEGER',
            ColumnType::BigInteger => $mysql || $pgsql ? 'BIGINT' : 'INTEGER',
            ColumnType::Decimal => ($mysql ? 'DECIMAL' : 'NUMERIC') . '(' . ($column->options['precision'] ?? 10) . ', ' . ($column->options['scale'] ?? 2) . ')',
            ColumnType::Double => $mysql ? 'DOUBLE' : ($pgsql ? 'DOUBLE PRECISION' : 'REAL'),
            ColumnType::Boolean => $mysql ? 'TINYINT(1)' : ($pgsql ? 'BOOLEAN' : 'INTEGER'),
            ColumnType::String => 'VARCHAR(' . ($column->options['length'] ?? 255) . ')',
            ColumnType::Text => 'TEXT',
            ColumnType::Date => $mysql || $pgsql ? 'DATE' : 'TEXT',
            ColumnType::DateTime => $mysql ? 'DATETIME' : ($pgsql ? 'TIMESTAMP(0) WITHOUT TIME ZONE' : 'TEXT'),
            ColumnType::Json => $mysql ? 'JSON' : ($pgsql ? 'JSONB' : 'TEXT'),
            ColumnType::Uuid => $mysql ? 'CHAR(36)' : ($pgsql ? 'UUID' : 'TEXT'),
            ColumnType::Binary => $mysql ? 'LONGBLOB' : ($pgsql ? 'BYTEA' : 'BLOB'),
        };
    }

    private function foreignKey(ForeignKeyDefinition $foreign): string
    {
        return 'CONSTRAINT ' . $this->id($foreign->name)
            . ' FOREIGN KEY (' . $this->columnList($foreign->columns) . ')'
            . ' REFERENCES ' . $this->id($foreign->referencedTable()) . ' (' . $this->id($foreign->referencedColumn()) . ')'
            . ' ON DELETE ' . $foreign->deleteAction()
            . ' ON UPDATE ' . $foreign->updateAction();
    }

    /** @return list<string> */
    private function indexStatements(Blueprint $blueprint): array
    {
        $statements = [];
        foreach ($blueprint->indexes() as $index) {
            $statements[] = 'CREATE ' . ($index['kind'] === 'unique' ? 'UNIQUE ' : '') . 'INDEX ' . $this->id($index['name'])
                . ' ON ' . $this->id($blueprint->table) . ' (' . $this->columnList($index['columns']) . ')';
        }

        return $statements;
    }

    /** @param list<string> $columns */
    private function columnList(array $columns): string
    {
        return implode(', ', array_map(fn (string $column): string => $this->id($column), $columns));
    }

    /** A single, undotted identifier. */
    private function id(string $name): string
    {
        if (str_contains($name, '.')) {
            throw new SchemaException('Schema names must be single identifiers.');
        }

        return $this->connection->quoteIdentifier($name);
    }
}
