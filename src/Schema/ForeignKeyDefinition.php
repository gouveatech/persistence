<?php

declare(strict_types=1);

namespace GouveaTech\Persistence\Schema;

use GouveaTech\Persistence\Exception\SchemaException;

/** A foreign key constraint. SQLite enforces it only when the connection runs `PRAGMA foreign_keys = ON`. */
final class ForeignKeyDefinition
{
    private const ACTIONS = ['CASCADE', 'RESTRICT', 'SET NULL', 'NO ACTION'];

    private ?string $referencedTable = null;

    private string $referencedColumn = 'id';

    private string $onDelete = 'RESTRICT';

    private string $onUpdate = 'RESTRICT';

    /**
     * @internal Create through Blueprint::foreign() or ColumnDefinition::references().
     * @param list<string> $columns
     */
    public function __construct(public readonly array $columns, public readonly string $name)
    {
    }

    public function references(string $table, string $column = 'id'): self
    {
        $this->referencedTable = $table;
        $this->referencedColumn = $column;

        return $this;
    }

    /** `cascade`, `restrict`, `set null` or `no action`. */
    public function onDelete(string $action): self
    {
        $this->onDelete = self::action($action);

        return $this;
    }

    public function onUpdate(string $action): self
    {
        $this->onUpdate = self::action($action);

        return $this;
    }

    public function referencedTable(): string
    {
        if ($this->referencedTable === null) {
            throw new SchemaException('A foreign key needs references(table, column).');
        }

        return $this->referencedTable;
    }

    public function referencedColumn(): string
    {
        return $this->referencedColumn;
    }

    public function deleteAction(): string
    {
        return $this->onDelete;
    }

    public function updateAction(): string
    {
        return $this->onUpdate;
    }

    private static function action(string $action): string
    {
        $action = strtoupper(trim(preg_replace('/\s+/', ' ', $action) ?? ''));
        if (!in_array($action, self::ACTIONS, true)) {
            throw new SchemaException('Foreign key actions are CASCADE, RESTRICT, SET NULL or NO ACTION.');
        }

        return $action;
    }
}
