<?php

declare(strict_types=1);

namespace GouveaTech\Persistence\Schema;

use GouveaTech\Persistence\Exception\SchemaException;

/** One column of a Blueprint. Modifiers return the definition so they can be chained. */
final class ColumnDefinition
{
    private bool $nullable = false;

    private bool $hasDefault = false;

    private string|int|float|bool|null $default = null;

    private bool $useCurrent = false;

    private bool $unsigned = false;

    /**
     * @internal Create columns through Blueprint methods.
     * @param array{length?: int, precision?: int, scale?: int} $options
     */
    public function __construct(
        private readonly Blueprint $blueprint,
        public readonly string $name,
        public readonly ColumnType $type,
        public readonly array $options = [],
    ) {
    }

    public function nullable(bool $nullable = true): self
    {
        if ($this->type === ColumnType::Id) {
            throw new SchemaException('An identity primary key cannot be nullable.');
        }
        $this->nullable = $nullable;

        return $this;
    }

    /**
     * A literal default, quoted by the driver. Text, JSON and binary columns accept no default (MySQL refuses
     * them); a NULL default requires nullable().
     */
    public function default(string|int|float|bool|null $value): self
    {
        if (!$this->type->acceptsDefault()) {
            throw new SchemaException('This column type does not accept a default value.');
        }
        if (!$this->type->acceptsValue($value)) {
            throw new SchemaException('The default value does not match the column type.');
        }
        $this->hasDefault = true;
        $this->default = $value;
        $this->useCurrent = false;

        return $this;
    }

    /** DEFAULT CURRENT_TIMESTAMP, for dateTime columns. The value uses the database session's time zone. */
    public function useCurrent(): self
    {
        if ($this->type !== ColumnType::DateTime) {
            throw new SchemaException('Only dateTime columns can default to the current timestamp.');
        }
        $this->useCurrent = true;
        $this->hasDefault = false;

        return $this;
    }

    /** UNSIGNED on MySQL; a CHECK (column >= 0) constraint on PostgreSQL and SQLite. */
    public function unsigned(): self
    {
        if (!$this->type->isNumeric()) {
            throw new SchemaException('Only numeric columns can be unsigned.');
        }
        $this->unsigned = true;

        return $this;
    }

    /** Add a single-column unique index. */
    public function unique(?string $name = null): self
    {
        $this->blueprint->unique([$this->name], $name);

        return $this;
    }

    /** Add a single-column index. */
    public function index(?string $name = null): self
    {
        $this->blueprint->index([$this->name], $name);

        return $this;
    }

    /** Add a foreign key from this column to `$table.$column`. */
    public function references(string $table, string $column = 'id'): ForeignKeyDefinition
    {
        return $this->blueprint->foreign($this->name)->references($table, $column);
    }

    public function isNullable(): bool
    {
        return $this->nullable;
    }

    public function hasDefault(): bool
    {
        return $this->hasDefault;
    }

    public function defaultValue(): string|int|float|bool|null
    {
        return $this->default;
    }

    public function usesCurrentTimestamp(): bool
    {
        return $this->useCurrent;
    }

    public function isUnsigned(): bool
    {
        return $this->unsigned;
    }
}
