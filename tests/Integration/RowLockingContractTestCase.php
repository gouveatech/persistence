<?php

declare(strict_types=1);

namespace GouveaTech\Persistence\Tests\Integration;

use GouveaTech\Persistence\Schema\Blueprint;
use GouveaTech\Persistence\Schema\SchemaBuilder;

/** Engines with row locks: a real deadlock between two processes is retried, and callbacks run once each. */
abstract class RowLockingContractTestCase extends DatabaseContractTestCase
{
    public function test_a_real_deadlock_is_retried_and_each_after_commit_runs_once(): void
    {
        $db = $this->db();
        $table = $this->table('accounts');
        (new SchemaBuilder($db))->create($table, static function (Blueprint $t): void {
            $t->integer('id');
            $t->integer('counter')->default(0);
            $t->primary('id');
        });
        $db->table($table)->insert(['id' => 1]);
        $db->table($table)->insert(['id' => 2]);

        $flags = $this->migrationDirectory('flags');
        $marker = $this->temporaryRoot . DIRECTORY_SEPARATOR . 'committed.log';
        $results = Workers::runAll([
            ['deadlock', $this->engine(), '', $table, '1', '2', $flags, $marker],
            ['deadlock', $this->engine(), '', $table, '2', '1', $flags, $marker],
        ]);

        $attempts = array_map(static fn (array $result): int => self::integer($result['attempts'] ?? null), $results);
        self::assertGreaterThan(2, array_sum($attempts), 'No deadlock happened, so the retry was not exercised: ' . json_encode($results));
        self::assertSame([2, 2], array_map(
            static fn (array $row): int => self::integer($row['counter']),
            $db->table($table)->orderBy('id')->get(),
        ));

        $lines = file($marker, FILE_IGNORE_NEW_LINES) ?: [];
        sort($lines);
        self::assertSame(['committed by 1', 'committed by 2'], $lines, 'An after-commit callback ran for a failed attempt or twice.');
    }
}
