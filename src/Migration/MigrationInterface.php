<?php

declare(strict_types=1);

namespace GouveaTech\Persistence\Migration;

use GouveaTech\DataLayer\Connection;

/** A trusted, versioned schema change. Migration files are application code. */
interface MigrationInterface
{
    public function up(Connection $connection): void;

    public function down(Connection $connection): void;
}
