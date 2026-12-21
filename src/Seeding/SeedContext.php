<?php

declare(strict_types=1);

namespace GouveaTech\Persistence\Seeding;

use GouveaTech\DataLayer\Connection;
use GouveaTech\Persistence\Factory\FakeData;
use GouveaTech\Persistence\Transaction\TransactionManager;

/** What a seeder can use: the connection, the shared synthetic-data generator and other seeders. */
final class SeedContext
{
    /** @internal Created by SeederRunner. */
    public function __construct(
        private readonly SeederRunner $runner,
        private readonly TransactionManager $transactions,
        private readonly FakeData $fake,
    ) {
    }

    public function connection(): Connection
    {
        return $this->transactions->connection();
    }

    /** Deterministic synthetic data, shared by every seeder of the run. */
    public function fake(): FakeData
    {
        return $this->fake;
    }

    /**
     * Run other seeders now, in the same transaction.
     *
     * @param SeederInterface|class-string<SeederInterface> ...$seeders
     */
    public function call(SeederInterface|string ...$seeders): void
    {
        foreach ($seeders as $seeder) {
            $this->runner->runNested($seeder, $this);
        }
    }

    /**
     * Run `$callback` only after the whole seeding transaction commits (it never runs if seeding fails).
     *
     * @param callable(): mixed $callback
     */
    public function afterCommit(callable $callback): void
    {
        $this->transactions->afterCommit($callback);
    }
}
