<?php

declare(strict_types=1);

namespace GouveaTech\Persistence\Migration;

final class DiscoveredMigration
{
    public function __construct(
        public readonly string $id,
        public readonly string $checksum,
        public readonly MigrationInterface $migration,
    ) {
    }
}
