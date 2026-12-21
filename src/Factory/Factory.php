<?php

declare(strict_types=1);

namespace GouveaTech\Persistence\Factory;

use Closure;
use GouveaTech\DataLayer\Connection;
use GouveaTech\Persistence\Exception\FactoryException;

/**
 * Builds synthetic rows for one table. Subclasses name the table and describe one row; state() and count()
 * return modified copies, so a base factory can be reused. Copies share the FakeData generator, so sequence
 * numbers never repeat within a generator.
 *
 * Rows are inserted with the DataLayer query builder: column names are validated identifiers and values are
 * bound parameters. Do not build factory values from untrusted input; factories exist for tests and seeders.
 */
abstract class Factory
{
    private const MAX_COUNT = 10_000;

    private int $count = 1;

    /** @var list<array<mixed>|Closure(array<string, scalar|null>, FakeData): array<mixed>> */
    private array $states = [];

    final public function __construct(private readonly FakeData $fake = new FakeData())
    {
    }

    abstract public function table(): string;

    /**
     * One row, keyed by column name, with scalar or null values (checked when the row is built).
     * `$sequence` is 1, 2, 3... for this factory class within the generator.
     *
     * @return array<mixed>
     */
    abstract protected function definition(FakeData $fake, int $sequence): array;

    public static function new(FakeData $fake = new FakeData()): static
    {
        return new static($fake);
    }

    public function fake(): FakeData
    {
        return $this->fake;
    }

    /**
     * Values, or a Closure receiving the row so far, applied over the definition in the order given.
     *
     * @param array<mixed>|Closure(array<string, scalar|null>, FakeData): array<mixed> $state
     */
    public function state(array|Closure $state): static
    {
        $copy = clone $this;
        $copy->states[] = $state;

        return $copy;
    }

    public function count(int $count): static
    {
        if ($count < 1 || $count > self::MAX_COUNT) {
            throw new FactoryException('A factory makes between 1 and ' . self::MAX_COUNT . ' rows at a time.');
        }
        $copy = clone $this;
        $copy->count = $count;

        return $copy;
    }

    /**
     * Rows without touching the database.
     *
     * @param array<mixed> $overrides
     * @return list<array<string, scalar|null>>
     */
    public function make(array $overrides = []): array
    {
        $rows = [];
        for ($i = 0; $i < $this->count; $i++) {
            $rows[] = $this->build($overrides);
        }

        return $rows;
    }

    /**
     * @param array<mixed> $overrides
     * @return array<string, scalar|null>
     */
    public function makeOne(array $overrides = []): array
    {
        return $this->build($overrides);
    }

    /**
     * Insert the rows and return them. With `$keyColumn` (default `id`) the generated key is read back
     * (RETURNING on PostgreSQL, lastInsertId elsewhere) and set on each row; pass null for tables without an
     * auto-generated key. Wrap the call in a transaction to make a multi-row insert atomic.
     *
     * @param array<mixed> $overrides
     * @return list<array<string, scalar|null>>
     */
    public function create(Connection $connection, array $overrides = [], ?string $keyColumn = 'id'): array
    {
        $rows = [];
        foreach ($this->make($overrides) as $row) {
            if ($keyColumn === null || array_key_exists($keyColumn, $row)) {
                $connection->table($this->table())->insert($row);
            } else {
                $row[$keyColumn] = $connection->table($this->table())->insertGetId($row, $keyColumn);
            }
            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * @param array<mixed> $overrides
     * @return array<string, scalar|null>
     */
    public function createOne(Connection $connection, array $overrides = [], ?string $keyColumn = 'id'): array
    {
        return $this->count(1)->create($connection, $overrides, $keyColumn)[0];
    }

    /**
     * @param array<mixed> $overrides
     * @return array<string, scalar|null>
     */
    private function build(array $overrides): array
    {
        $row = self::validated($this->definition($this->fake, $this->fake->sequence(static::class)));
        foreach ($this->states as $state) {
            $row = self::validated(array_replace($row, $state instanceof Closure ? $state($row, $this->fake) : $state));
        }
        $row = self::validated(array_replace($row, $overrides));

        if ($row === []) {
            throw new FactoryException('A factory row needs at least one column.');
        }

        return $row;
    }

    /**
     * @param array<mixed> $row
     * @return array<string, scalar|null>
     */
    private static function validated(array $row): array
    {
        $valid = [];
        foreach ($row as $column => $value) {
            if (!is_string($column)) {
                throw new FactoryException('Factory rows must be keyed by column name.');
            }
            if ($value !== null && !is_scalar($value)) {
                throw new FactoryException('Factory values must be scalars or null.');
            }
            $valid[$column] = $value;
        }

        return $valid;
    }
}
