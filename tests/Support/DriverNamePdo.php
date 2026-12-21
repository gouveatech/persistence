<?php

declare(strict_types=1);

namespace GouveaTech\Persistence\Tests\Support;

use Closure;
use GouveaTech\DataLayer\Connection;
use PDO;

/** An in-memory SQLite PDO that reports another driver name, to inspect the DDL compiled for each dialect. */
final class DriverNamePdo extends PDO
{
    public function __construct(private readonly string $reportedDriver)
    {
        parent::__construct('sqlite::memory:', null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
    }

    public function getAttribute(int $attribute): mixed
    {
        return $attribute === PDO::ATTR_DRIVER_NAME ? $this->reportedDriver : parent::getAttribute($attribute);
    }

    /** A Connection over this PDO, created through DataLayer's private constructor (tests only). */
    public static function connection(string $driver): Connection
    {
        $pdo = new self($driver);
        $factory = Closure::bind(static fn (PDO $pdo): Connection => new Connection($pdo), null, Connection::class);

        return $factory($pdo);
    }
}
