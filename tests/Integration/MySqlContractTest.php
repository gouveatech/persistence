<?php

declare(strict_types=1);

namespace GouveaTech\Persistence\Tests\Integration;

final class MySqlContractTest extends RowLockingContractTestCase
{
    protected function engine(): string
    {
        return 'mysql';
    }
}
