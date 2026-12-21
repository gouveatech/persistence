<?php

declare(strict_types=1);

namespace GouveaTech\Persistence\Schema;

use GouveaTech\Persistence\Exception\SchemaException;

/**
 * The columns, indexes and constraints of one table, collected by SchemaBuilder::create() or ::table().
 * Names are validated as SQL identifiers when the statements are compiled; nothing here is executed directly.
 */
final class Blueprint
{
    private const MAX_INDEX_NAME = 60;

    /** @var list<ColumnDefinition> */
    private array $columns = [];

    /** @var list<array{kind: 'index'|'unique', columns: list<string>, name: string}> */
    private array $indexes = [];

    /** @var list<ForeignKeyDefinition> */
    private array $foreignKeys = [];

    /** @var list<string>|null */
    private ?array $primaryKey = null;

    /** @var list<array{kind: 'dropColumn', name: string}|array{kind: 'renameColumn', from: string, to: string}|array{kind: 'dropIndex', name: string}|array{kind: 'dropForeign', name: string}> */
    private array $changes = [];

    /** @internal Obtain through SchemaBuilder. */
    public function __construct(public readonly string $table, public readonly bool $creating)
    {
    }

    /** Auto-generated BIGINT primary key (UNSIGNED on MySQL). */
    public function id(string $name = 'id'): ColumnDefinition
    {
        if (!$this->creating) {
            throw new SchemaException('An identity primary key can only be added when the table is created.');
        }

        return $this->add($name, ColumnType::Id);
    }

    /** A BIGINT column that matches id() on every database, for foreign keys. */
    public function foreignId(string $name): ColumnDefinition
    {
        return $this->add($name, ColumnType::ForeignId);
    }

    public function smallInteger(string $name): ColumnDefinition
    {
        return $this->add($name, ColumnType::SmallInteger);
    }

    public function integer(string $name): ColumnDefinition
    {
        return $this->add($name, ColumnType::Integer);
    }

    public function bigInteger(string $name): ColumnDefinition
    {
        return $this->add($name, ColumnType::BigInteger);
    }

    /** Exact decimal. SQLite stores it with NUMERIC affinity and does not enforce precision or scale. */
    public function decimal(string $name, int $precision = 10, int $scale = 2): ColumnDefinition
    {
        if ($precision < 1 || $precision > 65 || $scale < 0 || $scale > 30 || $scale > $precision) {
            throw new SchemaException('Decimal precision must be 1-65 and scale 0-30, not above the precision.');
        }

        return $this->add($name, ColumnType::Decimal, ['precision' => $precision, 'scale' => $scale]);
    }

    public function double(string $name): ColumnDefinition
    {
        return $this->add($name, ColumnType::Double);
    }

    /** BOOLEAN on PostgreSQL, TINYINT(1) on MySQL, INTEGER restricted to 0/1 on SQLite. */
    public function boolean(string $name): ColumnDefinition
    {
        return $this->add($name, ColumnType::Boolean);
    }

    /** VARCHAR(length). SQLite does not enforce the length. */
    public function string(string $name, int $length = 255): ColumnDefinition
    {
        if ($length < 1 || $length > 16_000) {
            throw new SchemaException('String length must be between 1 and 16000.');
        }

        return $this->add($name, ColumnType::String, ['length' => $length]);
    }

    /** TEXT (up to 64 KiB on MySQL). */
    public function text(string $name): ColumnDefinition
    {
        return $this->add($name, ColumnType::Text);
    }

    public function date(string $name): ColumnDefinition
    {
        return $this->add($name, ColumnType::Date);
    }

    /** DATETIME / TIMESTAMP(0) without time zone / TEXT. Store UTC by convention. */
    public function dateTime(string $name): ColumnDefinition
    {
        return $this->add($name, ColumnType::DateTime);
    }

    /** Nullable `created_at` and `updated_at` dateTime columns. */
    public function timestamps(): void
    {
        $this->dateTime('created_at')->nullable();
        $this->dateTime('updated_at')->nullable();
    }

    /** JSON on MySQL, JSONB on PostgreSQL, TEXT on SQLite. */
    public function json(string $name): ColumnDefinition
    {
        return $this->add($name, ColumnType::Json);
    }

    /** UUID on PostgreSQL, CHAR(36) on MySQL, TEXT on SQLite. */
    public function uuid(string $name): ColumnDefinition
    {
        return $this->add($name, ColumnType::Uuid);
    }

    /** LONGBLOB / BYTEA / BLOB. */
    public function binary(string $name): ColumnDefinition
    {
        return $this->add($name, ColumnType::Binary);
    }

    /** @param string|list<string> $columns */
    public function index(string|array $columns, ?string $name = null): void
    {
        $columns = self::columnList($columns);
        $this->indexes[] = ['kind' => 'index', 'columns' => $columns, 'name' => $name ?? $this->indexName($columns, 'index')];
    }

    /** @param string|list<string> $columns */
    public function unique(string|array $columns, ?string $name = null): void
    {
        $columns = self::columnList($columns);
        $this->indexes[] = ['kind' => 'unique', 'columns' => $columns, 'name' => $name ?? $this->indexName($columns, 'unique')];
    }

    /**
     * Composite primary key, when the table is created. Do not combine with id().
     *
     * @param string|list<string> $columns
     */
    public function primary(string|array $columns): void
    {
        if (!$this->creating) {
            throw new SchemaException('A primary key can only be declared when the table is created.');
        }
        $this->primaryKey = self::columnList($columns);
    }

    /** @param string|list<string> $columns */
    public function foreign(string|array $columns, ?string $name = null): ForeignKeyDefinition
    {
        $columns = self::columnList($columns);
        $foreign = new ForeignKeyDefinition($columns, $name ?? $this->indexName($columns, 'foreign'));
        $this->foreignKeys[] = $foreign;

        return $foreign;
    }

    public function dropColumn(string ...$names): void
    {
        $this->assertAltering();
        foreach ($names as $name) {
            $this->changes[] = ['kind' => 'dropColumn', 'name' => $name];
        }
    }

    public function renameColumn(string $from, string $to): void
    {
        $this->assertAltering();
        $this->changes[] = ['kind' => 'renameColumn', 'from' => $from, 'to' => $to];
    }

    /** Drop an index or unique index by name (generated names: `{table}_{columns}_index|unique`). */
    public function dropIndex(string $name): void
    {
        $this->assertAltering();
        $this->changes[] = ['kind' => 'dropIndex', 'name' => $name];
    }

    public function dropUnique(string $name): void
    {
        $this->dropIndex($name);
    }

    /** Not supported by SQLite, which cannot alter constraints in place. */
    public function dropForeign(string $name): void
    {
        $this->assertAltering();
        $this->changes[] = ['kind' => 'dropForeign', 'name' => $name];
    }

    /** @return list<ColumnDefinition> */
    public function columns(): array
    {
        return $this->columns;
    }

    /** @return list<array{kind: 'index'|'unique', columns: list<string>, name: string}> */
    public function indexes(): array
    {
        return $this->indexes;
    }

    /** @return list<ForeignKeyDefinition> */
    public function foreignKeys(): array
    {
        return $this->foreignKeys;
    }

    /** @return list<string>|null */
    public function primaryKey(): ?array
    {
        return $this->primaryKey;
    }

    /** @return list<array{kind: 'dropColumn', name: string}|array{kind: 'renameColumn', from: string, to: string}|array{kind: 'dropIndex', name: string}|array{kind: 'dropForeign', name: string}> */
    public function changes(): array
    {
        return $this->changes;
    }

    /** @param array{length?: int, precision?: int, scale?: int} $options */
    private function add(string $name, ColumnType $type, array $options = []): ColumnDefinition
    {
        foreach ($this->columns as $column) {
            if ($column->name === $name) {
                throw new SchemaException('A column is declared twice.');
            }
        }
        $column = new ColumnDefinition($this, $name, $type, $options);
        $this->columns[] = $column;

        return $column;
    }

    private function assertAltering(): void
    {
        if ($this->creating) {
            throw new SchemaException('Drop and rename changes apply to existing tables; use SchemaBuilder::table().');
        }
    }

    /**
     * Deterministic, identifier-safe name; long names keep a hash suffix so they stay unique within 60 bytes.
     *
     * @param list<string> $columns
     */
    private function indexName(array $columns, string $suffix): string
    {
        $name = strtolower($this->table . '_' . implode('_', $columns) . '_' . $suffix);
        $name = preg_replace('/[^a-z0-9_]/', '_', $name) ?? $name;
        if (strlen($name) <= self::MAX_INDEX_NAME) {
            return $name;
        }

        return substr($name, 0, self::MAX_INDEX_NAME - 9) . '_' . substr(hash('sha256', $name), 0, 8);
    }

    /**
     * @param string|list<string> $columns
     * @return non-empty-list<string>
     */
    private static function columnList(string|array $columns): array
    {
        $columns = is_string($columns) ? [$columns] : $columns;
        if ($columns === []) {
            throw new SchemaException('At least one column is required.');
        }

        return $columns;
    }
}
