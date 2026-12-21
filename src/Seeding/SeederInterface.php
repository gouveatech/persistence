<?php

declare(strict_types=1);

namespace GouveaTech\Persistence\Seeding;

/**
 * Inserts synthetic data. A seeder runs inside the SeederRunner's transaction: everything it writes, including
 * the seeders it calls, is committed together or not at all.
 */
interface SeederInterface
{
    public function run(SeedContext $context): void;
}
