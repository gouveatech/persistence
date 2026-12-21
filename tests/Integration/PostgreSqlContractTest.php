<?php

declare(strict_types=1);

namespace GouveaTech\Persistence\Tests\Integration;

final class PostgreSqlContractTest extends RowLockingContractTestCase
{
    protected function engine(): string
    {
        return 'pgsql';
    }
}
