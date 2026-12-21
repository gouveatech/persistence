<?php

declare(strict_types=1);

namespace GouveaTech\Persistence\Tests\Integration;

use GouveaTech\DataLayer\Connection;
use GouveaTech\DataLayer\Exception\QueryException;
use GouveaTech\Persistence\Connection\ConnectionFactory;
use GouveaTech\Persistence\Connection\ConnectionRegistry;
use GouveaTech\Persistence\Exception\MigrationExecutionException;
use GouveaTech\Persistence\Exception\SchemaException;
use GouveaTech\Persistence\Factory\FakeData;
use GouveaTech\Persistence\Migration\MigrationRunner;
use GouveaTech\Persistence\Schema\Blueprint;
use GouveaTech\Persistence\Schema\SchemaBuilder;
use GouveaTech\Persistence\Tests\Support\IntegrationDatabase;
use GouveaTech\Persistence\Tests\Support\PersistenceTestCase;
use RuntimeException;
use Throwable;

/**
 * The behaviour every supported database must share. Each engine runs the same tests against a real server
 * (SQLite against a file); differences the package documents are asserted explicitly per engine.
 */
abstract class DatabaseContractTestCase extends PersistenceTestCase
{
    private ?ConnectionRegistry $registry = null;

    /** @var list<string> tables to drop after the test, dependants first */
    private array $tables = [];

    protected string $prefix = '';

    /** @return 'mysql'|'pgsql'|'sqlite' */
    abstract protected function engine(): string;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prefix = 'gtp_' . bin2hex(random_bytes(3)) . '_';
        $this->registry = $this->newRegistry();
        $this->dropHistory();
    }

    protected function tearDown(): void
    {
        if ($this->registry !== null) {
            $this->dropCreatedTables();
            $this->registry->close();
            $this->registry = null;
            gc_collect_cycles();
        }
        parent::tearDown();
    }

    /** In its own frame, so no reference to the connection outlives it (Windows cannot delete an open file). */
    private function dropCreatedTables(): void
    {
        try {
            $schema = new SchemaBuilder($this->db());
            foreach (array_reverse($this->tables) as $table) {
                $schema->dropIfExists($table);
            }
            $this->dropHistory();
        } catch (Throwable) {
            // The test database is disposable; cleanup must not hide the assertion that failed.
        }
    }

    protected function sqlitePath(): string
    {
        return $this->temporaryRoot . DIRECTORY_SEPARATOR . 'contract.sqlite';
    }

    protected function newRegistry(): ConnectionRegistry
    {
        return new ConnectionRegistry(new ConnectionFactory([
            'default' => IntegrationDatabase::config($this->engine(), $this->sqlitePath()),
        ]));
    }

    protected function registry(): ConnectionRegistry
    {
        return $this->registry ?? throw new RuntimeException('The registry is not open.');
    }

    protected function db(): Connection
    {
        return $this->registry()->connection();
    }

    protected function table(string $name): string
    {
        $table = $this->prefix . $name;
        $this->tables[] = $table;

        return $table;
    }

    protected static function integer(mixed $value): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/^-?\d+$/', $value) === 1) {
            return (int) $value;
        }

        throw new RuntimeException('Expected an integer from the database.');
    }

    protected static function boolean(mixed $value): bool
    {
        return match ($value) {
            true, 1, '1', 't' => true,
            false, 0, '0', 'f' => false,
            default => throw new RuntimeException('Expected a boolean from the database.'),
        };
    }

    /** Rows in the migration history; 0 when the table does not exist (SQLite rolls its creation back). */
    protected function historyCount(): int
    {
        $db = $this->db();
        if (!(new SchemaBuilder($db))->hasTable('gouveatech_schema_migrations')) {
            return 0;
        }

        return $this->scalarCount($db->scalar('SELECT COUNT(*) FROM ' . $db->quoteIdentifier('gouveatech_schema_migrations')));
    }

    private function dropHistory(): void
    {
        $this->db()->executeStatement('DROP TABLE IF EXISTS ' . $this->db()->quoteIdentifier('gouveatech_schema_migrations'));
    }

    /** @return array{0: string, 1: string} customers and orders tables */
    private function createShop(SchemaBuilder $schema): array
    {
        $customers = $this->table('customers');
        $orders = $this->table('orders');
        $schema->create($customers, static function (Blueprint $t): void {
            $t->id();
            $t->string('email', 120)->unique();
            $t->boolean('active')->default(true);
            $t->timestamps();
        });
        $schema->create($orders, static function (Blueprint $t) use ($customers): void {
            $t->id();
            $t->foreignId('customer_id')->references($customers)->onDelete('cascade');
            $t->string('code', 40);
            $t->decimal('total', 12, 2)->default('0.00');
            $t->integer('quantity')->unsigned()->default(1);
            $t->json('payload')->nullable();
            $t->uuid('public_id');
            $t->dateTime('placed_at')->useCurrent();
            $t->index(['customer_id', 'placed_at']);
            $t->unique('code');
        });

        return [$customers, $orders];
    }

    public function test_schema_builder_creates_working_tables_with_keys_and_constraints(): void
    {
        $db = $this->db();
        if ($this->engine() === 'sqlite') {
            $db->executeStatement('PRAGMA foreign_keys = ON');
        }
        $schema = new SchemaBuilder($db);
        [$customers, $orders] = $this->createShop($schema);
        self::assertTrue($schema->hasTable($orders));
        self::assertTrue($schema->hasColumn($orders, 'public_id'));
        self::assertFalse($schema->hasColumn($orders, 'missing'));
        self::assertFalse($schema->hasTable($this->prefix . 'missing'));

        $fake = new FakeData('contract');
        $customer = $db->table($customers)->insertGetId(['email' => $fake->email()]);
        $db->table($orders)->insert(['customer_id' => $customer, 'code' => 'A-1', 'public_id' => $fake->uuid(), 'payload' => '{"ok":true}']);
        $row = $db->table($orders)->first();
        self::assertNotNull($row);
        self::assertSame(1, self::integer($row['quantity']));
        self::assertSame('0.00', number_format((float) (is_numeric($row['total']) ? $row['total'] : 'NaN'), 2, '.', ''));
        self::assertNotNull($row['placed_at']);
        $active = $db->table($customers)->first();
        self::assertNotNull($active);
        self::assertTrue(self::boolean($active['active']));

        $this->assertRefused(fn () => $db->table($orders)->insert(['customer_id' => $customer, 'code' => 'A-1', 'public_id' => $fake->uuid()]), 'unique index');
        $this->assertRefused(fn () => $db->table($orders)->insert(['customer_id' => 999_999, 'code' => 'A-2', 'public_id' => $fake->uuid()]), 'foreign key');
        $this->assertRefused(fn () => $db->table($orders)->insert(['customer_id' => $customer, 'code' => 'A-3', 'public_id' => $fake->uuid(), 'quantity' => -1]), 'unsigned');

        $db->table($customers)->where('id', '=', $customer)->delete();
        self::assertSame(0, $db->table($orders)->count(), 'ON DELETE CASCADE did not apply.');

        if ($this->engine() === 'mysql') {
            // MySQL adopts the composite index for the foreign key (dropping its implicit one), so the index
            // cannot be dropped while the key exists. The failure surfaces as a SchemaException.
            try {
                $schema->table($orders, static fn (Blueprint $t) => $t->dropIndex($orders . '_customer_id_placed_at_index'));
                self::fail('MySQL dropped an index its foreign key depends on.');
            } catch (SchemaException $failure) {
                self::assertInstanceOf(QueryException::class, $failure->getPrevious());
            }
        }
        $schema->table($orders, function (Blueprint $t) use ($orders): void {
            $t->string('note')->nullable();
            $t->renameColumn('code', 'reference');
            if ($this->engine() !== 'sqlite') {
                $t->dropForeign($orders . '_customer_id_foreign');
            }
            $t->dropIndex($orders . '_customer_id_placed_at_index');
        });
        self::assertTrue($schema->hasColumn($orders, 'note'));
        self::assertTrue($schema->hasColumn($orders, 'reference'));
        self::assertFalse($schema->hasColumn($orders, 'code'));
        if ($this->engine() !== 'sqlite') {
            $db->table($orders)->insert(['customer_id' => 999_999, 'reference' => 'B-1', 'public_id' => $fake->uuid()]);
            self::assertSame(1, $db->table($orders)->count(), 'The foreign key was not dropped.');
        }

        $renamed = $this->table('orders_archive');
        $schema->rename($orders, $renamed);
        self::assertFalse($schema->hasTable($orders));
        self::assertTrue($schema->hasTable($renamed));
        $schema->drop($renamed);
        self::assertFalse($schema->hasTable($renamed));
    }

    public function test_savepoints_recover_from_a_failed_statement_inside_the_transaction(): void
    {
        $db = $this->db();
        $schema = new SchemaBuilder($db);
        [$customers] = $this->createShop($schema);
        $manager = $this->registry()->transactions();
        $events = [];

        $manager->transaction(function (Connection $db) use ($manager, $customers, &$events): void {
            $db->table($customers)->insert(['email' => 'first@example.test']);
            $manager->afterCommit(function () use (&$events): void {
                $events[] = 'outer';
            });
            try {
                $manager->transaction(function (Connection $db) use ($manager, $customers, &$events): void {
                    $manager->afterCommit(function () use (&$events): void {
                        $events[] = 'discarded';
                    });
                    $db->table($customers)->insert(['email' => 'second@example.test']);
                    // A failing statement: on PostgreSQL it aborts the transaction until the savepoint is restored.
                    $db->table($customers)->insert(['email' => 'first@example.test']);
                });
                self::fail('The duplicate insert succeeded.');
            } catch (QueryException) {
            }
            $db->table($customers)->insert(['email' => 'third@example.test']);
            $manager->transaction(static function (Connection $db) use ($customers): void {
                $db->table($customers)->insert(['email' => 'fourth@example.test']);
            });
        });

        self::assertSame(['outer'], $events);
        $emails = array_column($db->table($customers)->select('email')->orderBy('id')->get(), 'email');
        self::assertSame(['first@example.test', 'third@example.test', 'fourth@example.test'], $emails);
        self::assertFalse($db->inTransaction());
    }

    public function test_migrations_roll_back_by_batch(): void
    {
        $db = $this->db();
        $directory = $this->migrationDirectory();
        $runner = new MigrationRunner($this->registry(), $directory);
        $quoted = [];
        foreach (['a', 'b', 'c'] as $suffix) {
            $quoted[$suffix] = $db->quoteIdentifier($this->table('mig_' . $suffix));
        }
        $this->writeMigration($directory, '20261221000001', 'create_a', ['CREATE TABLE ' . $quoted['a'] . ' (id INTEGER)'], ['DROP TABLE ' . $quoted['a']]);
        $this->writeMigration($directory, '20261221000002', 'create_b', ['CREATE TABLE ' . $quoted['b'] . ' (id INTEGER)'], ['DROP TABLE ' . $quoted['b']]);
        self::assertCount(2, $runner->migrate());
        $this->writeMigration($directory, '20261221000003', 'create_c', ['CREATE TABLE ' . $quoted['c'] . ' (id INTEGER)'], ['DROP TABLE ' . $quoted['c']]);
        self::assertSame(['20261221000003_create_c'], $runner->migrate());

        $schema = new SchemaBuilder($db);
        self::assertSame(['20261221000003_create_c'], $runner->rollbackBatch());
        self::assertFalse($schema->hasTable($this->prefix . 'mig_c'));
        self::assertTrue($schema->hasTable($this->prefix . 'mig_b'));
        self::assertSame(['20261221000002_create_b', '20261221000001_create_a'], $runner->rollbackBatch());
        self::assertFalse($schema->hasTable($this->prefix . 'mig_a'));
        self::assertSame(0, $this->historyCount());
    }

    public function test_a_failed_migration_is_atomic_where_the_database_allows_it(): void
    {
        $db = $this->db();
        $directory = $this->migrationDirectory();
        $table = $db->quoteIdentifier($this->table('half_applied'));
        $this->writeMigration($directory, '20261221000001', 'half', ['CREATE TABLE ' . $table . ' (id INTEGER)'], ['DROP TABLE ' . $table], true);

        try {
            (new MigrationRunner($this->registry(), $directory))->migrate();
            self::fail('The failing migration was swallowed.');
        } catch (MigrationExecutionException) {
        }

        $created = (new SchemaBuilder($db))->hasTable($this->prefix . 'half_applied');
        // MySQL commits DDL implicitly, so the table survives; PostgreSQL and SQLite undo it.
        self::assertSame($this->engine() === 'mysql', $created);
        self::assertSame(0, $this->historyCount());
    }

    public function test_concurrent_migrate_calls_apply_each_migration_once(): void
    {
        $db = $this->db();
        $directory = $this->migrationDirectory();
        $table = $db->quoteIdentifier($this->table('concurrent'));
        $this->writeMigration($directory, '20261221000001', 'slow', [
            'CREATE TABLE ' . $table . ' (id INTEGER)',
        ], ['DROP TABLE ' . $table]);
        // Hold the lock long enough for the other process to contend for it.
        file_put_contents(
            $directory . DIRECTORY_SEPARATOR . '20261221000002_pause.php',
            "<?php\nreturn new class implements GouveaTech\\Persistence\\Migration\\MigrationInterface {\n"
            . "    public function up(GouveaTech\\DataLayer\\Connection \$c): void { usleep(800000); }\n"
            . "    public function down(GouveaTech\\DataLayer\\Connection \$c): void {}\n};\n",
        );

        $results = Workers::runAll([
            ['migrate', $this->engine(), $this->sqlitePath(), $directory],
            ['migrate', $this->engine(), $this->sqlitePath(), $directory],
        ]);
        $applied = array_map(
            static fn (array $result): int => is_array($result['applied'] ?? null) ? count($result['applied']) : -1,
            $results,
        );
        sort($applied);
        self::assertSame([0, 2], $applied, 'Both processes applied migrations: ' . json_encode($results));
        self::assertSame(2, $this->historyCount());
    }

    private function assertRefused(callable $write, string $constraint): void
    {
        try {
            $write();
        } catch (QueryException) {
            return;
        }
        self::fail('The ' . $constraint . ' constraint was not enforced on ' . $this->engine() . '.');
    }
}
