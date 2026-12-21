<?php

declare(strict_types=1);

namespace GouveaTech\Persistence\Tests\Integration;

final class SqliteContractTest extends DatabaseContractTestCase
{
    protected function engine(): string
    {
        return 'sqlite';
    }
}
