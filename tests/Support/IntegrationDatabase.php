<?php

declare(strict_types=1);

namespace GouveaTech\Persistence\Tests\Support;

use GouveaTech\DataLayer\ConnectionConfig;
use PHPUnit\Framework\SkippedWithMessageException;
use RuntimeException;

/**
 * Connection settings for the MySQL and PostgreSQL integration suites, read from the environment:
 * GT_PERSISTENCE_{MYSQL|PGSQL}_DSN, _USER and _PASSWORD. The DSN must select a database whose name ends in
 * `_test`; the suites create and drop tables in it. Without a DSN the suite is skipped, unless
 * GT_PERSISTENCE_REQUIRE_{MYSQL|PGSQL}=1 (CI), which turns the missing DSN into a failure.
 */
final class IntegrationDatabase
{
    /** @param 'mysql'|'pgsql'|'sqlite' $engine */
    public static function config(string $engine, string $sqlitePath = ''): ConnectionConfig
    {
        if ($engine === 'sqlite') {
            return ConnectionConfig::sqlite($sqlitePath);
        }

        $prefix = 'GT_PERSISTENCE_' . strtoupper($engine);
        $dsn = getenv($prefix . '_DSN');
        if (!is_string($dsn) || trim($dsn) === '') {
            if (getenv('GT_PERSISTENCE_REQUIRE_' . strtoupper($engine)) === '1') {
                throw new RuntimeException('The ' . $engine . ' integration job requires ' . $prefix . '_DSN.');
            }

            throw new SkippedWithMessageException('A dedicated ' . $engine . ' test database was not configured (' . $prefix . '_DSN).');
        }
        if (preg_match('/(?:^|;)dbname=[A-Za-z0-9_]*_test(?:;|$)/', $dsn) !== 1) {
            throw new RuntimeException('The ' . $engine . ' test DSN must select a database ending in _test.');
        }

        $username = getenv($prefix . '_USER');
        $password = getenv($prefix . '_PASSWORD');

        return new ConnectionConfig(
            $dsn,
            is_string($username) && $username !== '' ? $username : null,
            is_string($password) ? $password : null,
        );
    }
}
