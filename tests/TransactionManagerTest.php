<?php

declare(strict_types=1);

namespace GouveaTech\Persistence\Tests;

use GouveaTech\Core\Application\Application;
use GouveaTech\Core\Application\ApplicationState;
use GouveaTech\Core\Lifecycle\WorkUnitType;
use GouveaTech\DataLayer\Connection;
use GouveaTech\DataLayer\ConnectionConfig;
use GouveaTech\Persistence\Connection\ConnectionRegistry;
use GouveaTech\Persistence\Exception\AfterCommitException;
use GouveaTech\Persistence\Exception\PersistenceException;
use GouveaTech\Persistence\Exception\TransactionRollbackException;
use GouveaTech\Persistence\Exception\TransactionStateException;
use GouveaTech\Persistence\Provider\PersistenceServiceProvider;
use GouveaTech\Persistence\Tests\Support\PersistenceTestCase;
use GouveaTech\Persistence\Transaction\TransactionManager;
use PDOException;
use RuntimeException;

final class TransactionManagerTest extends PersistenceTestCase
{
    /** @var list<string> */
    private array $log = [];

    private function manager(): TransactionManager
    {
        $manager = $this->sqliteRegistry()->transactions();
        $manager->connection()->executeStatement('CREATE TABLE items (name TEXT NOT NULL)');

        return $manager;
    }

    /** @return list<string> */
    private function names(Connection $connection): array
    {
        return array_map(
            static fn (array $row): string => is_string($row['name'] ?? null) ? $row['name'] : '',
            $connection->select('SELECT name FROM items ORDER BY rowid'),
        );
    }

    public function test_nested_levels_use_savepoints_and_a_failed_level_undoes_only_itself(): void
    {
        $manager = $this->manager();
        $connection = $manager->connection();
        $levels = [];

        $result = $manager->transaction(function (Connection $db) use ($manager, &$levels): string {
            $levels[] = $manager->level();
            $db->table('items')->insert(['name' => 'outer']);
            $manager->transaction(function (Connection $db) use ($manager, &$levels): void {
                $levels[] = $manager->level();
                $db->table('items')->insert(['name' => 'kept']);
            });
            try {
                $manager->transaction(function (Connection $db) use ($manager, &$levels): void {
                    $levels[] = $manager->level();
                    $db->table('items')->insert(['name' => 'undone']);
                    $manager->transaction(static function (Connection $db): void {
                        $db->table('items')->insert(['name' => 'undone-deeper']);
                    });

                    throw new RuntimeException('inner failure');
                });
            } catch (RuntimeException $failure) {
                self::assertSame('inner failure', $failure->getMessage());
            }
            $db->table('items')->insert(['name' => 'after']);

            return 'done';
        });

        self::assertSame('done', $result);
        self::assertSame([1, 2, 2], $levels);
        self::assertSame(0, $manager->level());
        self::assertFalse($connection->inTransaction());
        self::assertSame(['outer', 'kept', 'after'], $this->names($connection));
    }

    public function test_a_failure_at_the_outermost_level_rolls_everything_back(): void
    {
        $manager = $this->manager();
        try {
            $manager->transaction(function (Connection $db) use ($manager): void {
                $db->table('items')->insert(['name' => 'a']);
                $manager->transaction(static fn (Connection $db): int => $db->table('items')->insert(['name' => 'b']));

                throw new RuntimeException('outer failure');
            });
        } catch (RuntimeException) {
        }

        self::assertSame([], $this->names($manager->connection()));
        self::assertFalse($manager->inTransaction());
    }

    public function test_after_commit_callbacks_run_once_in_order_and_only_for_committed_levels(): void
    {
        $manager = $this->manager();

        $manager->transaction(function () use ($manager): void {
            $manager->afterCommit(fn () => $this->log[] = 'outer');
            $manager->transaction(function () use ($manager): void {
                $manager->afterCommit(fn () => $this->log[] = 'released savepoint');
            });
            try {
                $manager->transaction(function () use ($manager): void {
                    $manager->afterCommit(fn () => $this->log[] = 'rolled-back savepoint');

                    throw new RuntimeException('discard');
                });
            } catch (RuntimeException) {
            }
            $manager->afterCommit(fn () => $this->log[] = 'last');
            self::assertSame([], $this->log, 'A callback ran before the commit.');
        });
        self::assertSame(['outer', 'released savepoint', 'last'], $this->loggedCallbacks());
        $this->log = [];

        try {
            $manager->transaction(function () use ($manager): void {
                $manager->afterCommit(fn () => $this->log[] = 'never');

                throw new RuntimeException('rollback');
            });
        } catch (RuntimeException) {
        }
        $manager->afterCommit(fn () => $this->log[] = 'immediate');
        self::assertSame(['immediate'], $this->loggedCallbacks(), 'The rolled-back callback ran.');
    }

    public function test_after_commit_failures_are_collected_after_the_data_is_committed(): void
    {
        $manager = $this->manager();
        $ran = [];
        try {
            $manager->transaction(function (Connection $db) use ($manager, &$ran): string {
                $db->table('items')->insert(['name' => 'committed']);
                $manager->afterCommit(static function (): never {
                    throw new RuntimeException('first');
                });
                $manager->afterCommit(function () use (&$ran): void {
                    $ran[] = 'second still runs';
                });
                $manager->afterCommit(static function (): never {
                    throw new RuntimeException('third');
                });

                return 'value';
            }, 3);
            self::fail('Callback failures were swallowed.');
        } catch (AfterCommitException $failure) {
            self::assertSame('value', $failure->result);
            self::assertCount(2, $failure->failures);
            self::assertSame('first', $failure->failures[0]->getMessage());
            self::assertSame('third', $failure->failures[1]->getMessage());
        }

        self::assertSame(['second still runs'], $ran);
        self::assertSame(['committed'], $this->names($manager->connection()), 'The commit must not be retried or undone.');
    }

    public function test_transactions_opened_outside_the_manager_are_detected(): void
    {
        $manager = $this->manager();
        $connection = $manager->connection();
        $connection->beginTransaction();
        try {
            $manager->transaction(static fn (): int => 0);
            self::fail('An unmanaged transaction was not detected.');
        } catch (TransactionStateException) {
        }
        try {
            $manager->afterCommit(static function (): void {
            });
            self::fail('A callback ran inside an unmanaged transaction.');
        } catch (TransactionStateException) {
        }
        $connection->rollBack();

        try {
            $manager->transaction(static function (Connection $db): void {
                $db->commit();
            });
            self::fail('A commit behind the manager\'s back was not detected.');
        } catch (TransactionStateException) {
        }
        self::assertSame(0, $manager->level());
    }

    public function test_retries_only_deadlocks_and_serialization_failures_at_the_outermost_level(): void
    {
        $manager = $this->manager();
        $attempts = 0;
        $result = $manager->transaction(function (Connection $db) use (&$attempts): int {
            $attempts++;
            $db->table('items')->insert(['name' => 'attempt ' . $attempts]);
            if ($attempts < 3) {
                throw self::sqlState($attempts === 1 ? '40001' : '40P01');
            }

            return $attempts;
        }, 3);
        self::assertSame(3, $result);
        self::assertSame(['attempt 3'], $this->names($manager->connection()));

        $attempts = 0;
        try {
            $manager->transaction(function () use (&$attempts): void {
                $attempts++;

                throw self::sqlState('23000');
            }, 5);
        } catch (PDOException) {
        }
        self::assertSame(1, $attempts, 'A constraint violation must not be retried.');

        $attempts = 0;
        try {
            $manager->transaction(function () use (&$attempts): void {
                $attempts++;

                throw self::sqlState('40001');
            }, 2);
        } catch (PDOException) {
        }
        self::assertSame(2, $attempts);

        try {
            $manager->transaction(static function () use ($manager): void {
                $manager->transaction(static fn (): int => 0, 2);
            });
            self::fail('A nested level accepted retries.');
        } catch (TransactionStateException) {
        }

        $this->expectException(PersistenceException::class);
        $manager->transaction(static fn (): int => 0, 0);
    }

    public function test_a_deadlock_inside_a_savepoint_makes_the_whole_transaction_roll_back(): void
    {
        $manager = $this->manager();
        $attempts = 0;
        $manager->transaction(function (Connection $db) use ($manager, &$attempts): void {
            $attempts++;
            $db->table('items')->insert(['name' => 'try ' . $attempts]);
            if ($attempts === 1) {
                try {
                    $manager->transaction(static function (): never {
                        throw self::sqlState('40001');
                    });
                } catch (PDOException) {
                    // Swallowing the deadlock must not let the outer transaction commit.
                }
            }
        }, 2);

        self::assertSame(2, $attempts);
        self::assertSame(['try 2'], $this->names($manager->connection()));
    }

    public function test_a_savepoint_that_cannot_be_restored_marks_the_transaction_rollback_only(): void
    {
        $manager = $this->manager();
        try {
            $manager->transaction(function (Connection $db) use ($manager): void {
                $db->table('items')->insert(['name' => 'lost']);
                try {
                    $manager->transaction(static function (Connection $db): never {
                        $db->executeStatement('RELEASE SAVEPOINT "gt_savepoint_1"');

                        throw new RuntimeException('inner');
                    });
                } catch (TransactionRollbackException $failure) {
                    self::assertSame('inner', $failure->getPrevious()?->getMessage());
                }
                try {
                    $manager->transaction(static fn (): int => 0);
                    self::fail('A rollback-only transaction opened a new savepoint.');
                } catch (TransactionStateException) {
                }
            });
            self::fail('A rollback-only transaction committed.');
        } catch (TransactionStateException) {
        }

        self::assertSame([], $this->names($manager->connection()));
    }

    public function test_each_core_work_unit_gets_its_own_manager_and_an_open_transaction_is_rolled_back_at_scope_end(): void
    {
        $path = $this->temporaryRoot . DIRECTORY_SEPARATOR . 'scope.sqlite';
        $application = new Application();
        $application->registerProvider(new PersistenceServiceProvider(['default' => ConnectionConfig::sqlite($path)]));
        $managers = [];
        $ran = [];

        try {
            $application->boot();
            $application->run(WorkUnitType::HTTP_REQUEST, function () use ($application, &$managers): void {
                $manager = $application->container()->get(TransactionManager::class);
                $registry = $application->container()->get(ConnectionRegistry::class);
                self::assertInstanceOf(TransactionManager::class, $manager);
                self::assertInstanceOf(ConnectionRegistry::class, $registry);
                self::assertSame($manager, $registry->transactions());
                $managers[] = $manager;
                $manager->connection()->executeStatement('CREATE TABLE items (name TEXT NOT NULL)');
                // Simulate a work unit that ends with a transaction still open (for example a fatal path).
                $manager->connection()->beginTransaction();
                $manager->connection()->table('items')->insert(['name' => 'uncommitted']);
            });
            $application->run(WorkUnitType::HTTP_REQUEST, function () use ($application, &$managers, &$ran): void {
                $manager = $application->container()->get(TransactionManager::class);
                self::assertInstanceOf(TransactionManager::class, $manager);
                $managers[] = $manager;
                self::assertSame(0, $manager->level());
                self::assertSame([], $this->names($manager->connection()));
                $manager->transaction(function () use ($manager, &$ran): void {
                    $manager->afterCommit(function () use (&$ran): void {
                        $ran[] = 'second scope';
                    });
                });
            });
        } finally {
            if ($application->state() === ApplicationState::RUNNING) {
                $application->shutdown();
            }
        }

        self::assertCount(2, $managers);
        self::assertNotSame($managers[0], $managers[1]);
        self::assertSame(['second scope'], $ran);
    }

    public function test_closing_a_registry_abandons_open_transactions_without_running_callbacks(): void
    {
        $path = $this->temporaryRoot . DIRECTORY_SEPARATOR . 'close.sqlite';
        $registry = $this->sqliteRegistry($path);
        $manager = $registry->transactions();
        $manager->connection()->executeStatement('CREATE TABLE items (name TEXT NOT NULL)');
        $ran = false;

        try {
            $manager->transaction(function (Connection $db) use ($manager, $registry, &$ran): void {
                $db->table('items')->insert(['name' => 'abandoned']);
                $manager->afterCommit(function () use (&$ran): void {
                    $ran = true;
                });
                $registry->close();
            });
        } catch (\Throwable) {
            // The connection was closed under the operation; what matters is what reached the database.
        }

        self::assertFalse($ran);
        $reader = $this->sqliteRegistry($path)->connection();
        self::assertSame([], $this->names($reader));
    }

    /** @return list<string> read through a method: callbacks append to the log behind PHPStan's back */
    private function loggedCallbacks(): array
    {
        return $this->log;
    }

    private static function sqlState(string $state): PDOException
    {
        $failure = new PDOException('SQLSTATE[' . $state . ']: synthetic');
        $failure->errorInfo = [$state, 0, 'synthetic'];

        return $failure;
    }
}
