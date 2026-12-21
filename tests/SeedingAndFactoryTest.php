<?php

declare(strict_types=1);

namespace GouveaTech\Persistence\Tests;

use Closure;
use GouveaTech\BrazilianData\Cep;
use GouveaTech\BrazilianData\Cnpj;
use GouveaTech\BrazilianData\Cpf;
use GouveaTech\BrazilianData\Phone;
use GouveaTech\DataLayer\Connection;
use GouveaTech\Persistence\Exception\FactoryException;
use GouveaTech\Persistence\Exception\SeederException;
use GouveaTech\Persistence\Factory\BrazilianFakeData;
use GouveaTech\Persistence\Factory\Factory;
use GouveaTech\Persistence\Factory\FakeData;
use GouveaTech\Persistence\Schema\Blueprint;
use GouveaTech\Persistence\Schema\SchemaBuilder;
use GouveaTech\Persistence\Seeding\SeedContext;
use GouveaTech\Persistence\Seeding\SeederInterface;
use GouveaTech\Persistence\Seeding\SeederRunner;
use GouveaTech\Persistence\Tests\Support\PersistenceTestCase;
use GouveaTech\Persistence\Transaction\TransactionManager;
use RuntimeException;

final class SeedingAndFactoryTest extends PersistenceTestCase
{
    /** @var list<string> */
    public static array $events = [];

    protected function setUp(): void
    {
        parent::setUp();
        self::$events = [];
    }

    private function manager(): TransactionManager
    {
        $manager = $this->sqliteRegistry()->transactions();
        (new SchemaBuilder($manager->connection()))->create('customers', static function (Blueprint $t): void {
            $t->id();
            $t->string('name');
            $t->string('email')->unique();
            $t->boolean('active')->default(true);
            $t->string('tier', 20)->default('basic');
        });

        return $manager;
    }

    private function customerCount(Connection $connection): int
    {
        return $this->scalarCount($connection->table('customers')->count());
    }

    public function test_fake_data_is_deterministic_per_seed_and_within_bounds(): void
    {
        $sample = static function (FakeData $fake): array {
            return [
                $fake->int(-5, 5), $fake->float(0, 1, 3), $fake->bool(), $fake->digits(6), $fake->letters(4),
                $fake->sentence(), $fake->name(), $fake->email(), $fake->uuid(), $fake->date(), $fake->dateTime(),
            ];
        };
        self::assertSame($sample(new FakeData(42)), $sample(new FakeData(42)));
        self::assertNotSame($sample(new FakeData(42)), $sample(new FakeData(43)));

        $fake = new FakeData('bounds');
        $seen = [];
        for ($i = 0; $i < 2000; $i++) {
            $value = $fake->int(1, 6);
            self::assertGreaterThanOrEqual(1, $value);
            self::assertLessThanOrEqual(6, $value);
            $seen[$value] = ($seen[$value] ?? 0) + 1;
        }
        ksort($seen);
        self::assertSame([1, 2, 3, 4, 5, 6], array_keys($seen));
        foreach ($seen as $hits) {
            self::assertGreaterThan(250, $hits, 'The distribution is visibly skewed.');
        }

        self::assertSame(7, $fake->int(7, 7));
        self::assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $fake->uuid());
        self::assertMatchesRegularExpression('/^[a-z0-9.]+\.\d+@example\.test$/', $fake->email('João Ça'));
        self::assertStringStartsWith('joao.ca.', $fake->email('João Ça'));
        $date = $fake->date('2026-01-01', '2026-01-31');
        self::assertGreaterThanOrEqual('2026-01-01', $date);
        self::assertLessThanOrEqual('2026-01-31', $date);
        self::assertSame(1, $fake->sequence('x'));
        self::assertSame(2, $fake->sequence('x'));

        foreach ([
            static fn () => $fake->int(2, 1),
            static fn () => $fake->int(PHP_INT_MIN, PHP_INT_MAX),
            static fn () => $fake->pick([]),
            static fn () => $fake->float(1.001, 1.009, 2),
            static fn () => $fake->bool(1.5),
            static fn () => $fake->digits(0),
            static fn () => $fake->date('2026-02-01', '2026-01-01'),
            static fn () => $fake->date('yesterday'),
        ] as $invalid) {
            try {
                $invalid();
                self::fail('An invalid request was accepted.');
            } catch (FactoryException) {
            }
        }
    }

    public function test_float_rejects_scaled_bounds_outside_the_integer_sampler_without_warnings(): void
    {
        $fake = new FakeData('float-overflow');
        foreach ([[1.0e20, 1.1e20], [PHP_FLOAT_MAX, PHP_FLOAT_MAX]] as [$min, $max]) {
            $warning = null;
            set_error_handler(static function (int $severity, string $message) use (&$warning): bool {
                $warning = $message;

                return true;
            });

            try {
                $fake->float($min, $max);
                self::fail('Out-of-range float bounds were accepted.');
            } catch (FactoryException) {
            } finally {
                restore_error_handler();
            }

            self::assertNull($warning, 'Out-of-range float bounds must not emit a PHP warning.');
        }
    }

    public function test_factories_build_rows_with_states_overrides_and_unique_sequences(): void
    {
        $fake = new FakeData(7);
        $base = CustomerFactory::new($fake);
        $premium = $base->state(['tier' => 'premium']);
        $inactive = $premium->state(static fn (array $row): array => ['active' => false, 'name' => $row['name'] . ' (inativo)']);

        $rows = $inactive->count(3)->make(['tier' => 'gold']);
        self::assertCount(3, $rows);
        foreach ($rows as $row) {
            self::assertSame('gold', $row['tier']);
            self::assertFalse($row['active']);
            self::assertIsString($row['name']);
            self::assertStringEndsWith(' (inativo)', $row['name']);
        }
        self::assertSame('premium', $premium->makeOne()['tier']);
        self::assertSame('basic', $base->makeOne()['tier'], 'state() must not change the original factory.');
        $emails = array_column([...$rows, ...$base->count(5)->make()], 'email');
        self::assertCount(8, array_unique($emails), 'Sequences repeated across factory copies.');

        self::assertSame(
            CustomerFactory::new(new FakeData(9))->count(4)->make(),
            CustomerFactory::new(new FakeData(9))->count(4)->make(),
        );

        foreach ([
            static fn () => $base->count(0),
            static fn () => $base->makeOne(['name' => ['not', 'scalar']]),
            static fn () => $base->state(static fn (): array => [1 => 'positional'])->makeOne(),
        ] as $invalid) {
            try {
                $invalid();
                self::fail('An invalid factory use was accepted.');
            } catch (FactoryException) {
            }
        }
    }

    public function test_factories_insert_rows_and_read_back_generated_keys(): void
    {
        $manager = $this->manager();
        $connection = $manager->connection();

        $rows = CustomerFactory::new(new FakeData(1))->count(3)->create($connection);
        self::assertSame([1, 2, 3], array_map(static fn (array $row): int => is_numeric($row['id']) ? (int) $row['id'] : 0, $rows));
        self::assertSame(3, $this->customerCount($connection));

        $explicit = CustomerFactory::new(new FakeData(2))->createOne($connection, ['id' => 50]);
        self::assertSame(50, $explicit['id']);
        $stored = $connection->table('customers')->where('id', '=', 50)->first();
        self::assertNotNull($stored);
        self::assertSame($explicit['email'], $stored['email']);

        $manager->transaction(static function (Connection $db): void {
            CustomerFactory::new(new FakeData(3))->count(2)->create($db);
        });
        self::assertSame(6, $this->customerCount($connection));
    }

    public function test_seeders_run_in_one_transaction_with_nested_calls_and_after_commit(): void
    {
        $manager = $this->manager();
        $runner = new SeederRunner($manager, new FakeData('seed'));

        $ran = $runner->run(DatabaseSeeder::class);
        self::assertSame([CustomerSeeder::class, PremiumSeeder::class, DatabaseSeeder::class], $ran);
        self::assertSame(['customers', 'premium', 'database', 'committed'], self::$events);
        self::assertSame(4, $this->customerCount($manager->connection()));

        self::$events = [];
        try {
            $runner->run(CustomerSeeder::class, new FailingSeeder());
            self::fail('A failing seeder did not propagate.');
        } catch (RuntimeException $failure) {
            self::assertSame('synthetic seeder failure', $failure->getMessage());
        }
        self::assertSame(4, $this->customerCount($manager->connection()), 'The failed run left rows behind.');
        self::assertSame(['customers'], self::$events, 'An after-commit callback ran for a rolled-back run.');
    }

    public function test_seeders_refuse_cycles_unknown_classes_and_reentrant_runs(): void
    {
        $manager = $this->manager();
        $runner = new SeederRunner($manager);

        foreach ([
            static fn () => $runner->run(CyclicSeederA::class),
            static fn () => $runner->run(new ReentrantSeeder($runner)),
        ] as $index => $invalid) {
            try {
                $invalid();
                self::fail('Invalid seeding #' . $index . ' was accepted.');
            } catch (SeederException) {
            }
        }
        self::assertSame(0, $this->customerCount($manager->connection()));
        self::assertSame([], $runner->run());

        $resolved = new SeederRunner($manager, new FakeData(), static fn (string $class): SeederInterface => new $class());
        self::assertSame([CustomerSeeder::class], $resolved->run(CustomerSeeder::class));
        $wrong = new SeederRunner($manager, new FakeData(), static fn (string $class): SeederInterface => new FailingSeeder());
        $this->expectException(SeederException::class);
        $wrong->run(CustomerSeeder::class);
    }

    public function test_brazilian_fake_data_is_valid_formatted_and_deterministic(): void
    {
        self::assertTrue(BrazilianFakeData::isAvailable());
        $br = new BrazilianFakeData(new FakeData('br'));
        for ($i = 0; $i < 200; $i++) {
            $cpf = $br->cpf();
            self::assertMatchesRegularExpression('/^\d{3}\.\d{3}\.\d{3}-\d{2}$/', $cpf);
            self::assertTrue(Cpf::isValid($cpf));
            $cnpj = $br->cnpj(false);
            self::assertMatchesRegularExpression('/^\d{14}$/', $cnpj);
            self::assertTrue(Cnpj::isValid($cnpj));
            self::assertTrue(Cep::isValid($br->cep()));
            $mobile = $br->mobilePhone();
            self::assertTrue(Phone::isValid($mobile));
            self::assertMatchesRegularExpression('/^\(\d{2}\) 9\d{4}-\d{4}$/', $mobile);
            self::assertTrue(Phone::isValid($br->landline()));
        }
        self::assertSame(2, strlen($br->state()));
        self::assertArrayHasKey('city', $br->city());

        $first = new BrazilianFakeData(new FakeData(5));
        $second = new BrazilianFakeData(new FakeData(5));
        self::assertSame([$first->cpf(), $first->cnpj(), $first->mobilePhone()], [$second->cpf(), $second->cnpj(), $second->mobilePhone()]);
    }
}

final class CustomerFactory extends Factory
{
    public function table(): string
    {
        return 'customers';
    }

    protected function definition(FakeData $fake, int $sequence): array
    {
        $name = $fake->name();

        return ['name' => $name, 'email' => $fake->email($name), 'active' => true, 'tier' => 'basic'];
    }
}

final class CustomerSeeder implements SeederInterface
{
    public function run(SeedContext $context): void
    {
        CustomerFactory::new($context->fake())->count(3)->create($context->connection());
        SeedingAndFactoryTest::$events[] = 'customers';
    }
}

final class PremiumSeeder implements SeederInterface
{
    public function run(SeedContext $context): void
    {
        CustomerFactory::new($context->fake())->state(['tier' => 'premium'])->create($context->connection());
        SeedingAndFactoryTest::$events[] = 'premium';
    }
}

final class DatabaseSeeder implements SeederInterface
{
    public function run(SeedContext $context): void
    {
        $context->call(CustomerSeeder::class, new PremiumSeeder());
        $context->afterCommit(static function (): void {
            SeedingAndFactoryTest::$events[] = 'committed';
        });
        SeedingAndFactoryTest::$events[] = 'database';
    }
}

final class FailingSeeder implements SeederInterface
{
    public function run(SeedContext $context): void
    {
        $context->afterCommit(static function (): void {
            SeedingAndFactoryTest::$events[] = 'must not run';
        });

        throw new RuntimeException('synthetic seeder failure');
    }
}

final class CyclicSeederA implements SeederInterface
{
    public function run(SeedContext $context): void
    {
        $context->call(CyclicSeederB::class);
    }
}

final class CyclicSeederB implements SeederInterface
{
    public function run(SeedContext $context): void
    {
        $context->call(CyclicSeederA::class);
    }
}

final class ReentrantSeeder implements SeederInterface
{
    public function __construct(private readonly SeederRunner $runner)
    {
    }

    public function run(SeedContext $context): void
    {
        $this->runner->run(new CustomerSeeder());
    }
}
