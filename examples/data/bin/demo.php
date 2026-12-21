<?php

declare(strict_types=1);

/*
 * Nested transactions, after-commit callbacks, the SchemaBuilder, factories and seeders on an in-memory SQLite
 * database with synthetic data only. Run: php examples/data/bin/demo.php
 */

use GouveaTech\DataLayer\Connection;
use GouveaTech\DataLayer\ConnectionConfig;
use GouveaTech\Persistence\Connection\ConnectionFactory;
use GouveaTech\Persistence\Connection\ConnectionRegistry;
use GouveaTech\Persistence\Factory\BrazilianFakeData;
use GouveaTech\Persistence\Factory\Factory;
use GouveaTech\Persistence\Factory\FakeData;
use GouveaTech\Persistence\Schema\Blueprint;
use GouveaTech\Persistence\Schema\SchemaBuilder;
use GouveaTech\Persistence\Seeding\SeedContext;
use GouveaTech\Persistence\Seeding\SeederInterface;
use GouveaTech\Persistence\Seeding\SeederRunner;

require dirname(__DIR__, 2) . '/bootstrap.php';

final class CustomerFactory extends Factory
{
    public function table(): string
    {
        return 'customers';
    }

    protected function definition(FakeData $fake, int $sequence): array
    {
        $name = $fake->name();
        $row = ['name' => $name, 'email' => $fake->email($name), 'document' => null, 'phone' => null];
        // PT-BR documents only when the optional gouveatech/brazilian-data package is installed.
        if (BrazilianFakeData::isAvailable()) {
            $br = new BrazilianFakeData($fake);
            $row['document'] = $br->cpf();
            $row['phone'] = $br->mobilePhone();
        }

        return $row;
    }
}

final class DemoSeeder implements SeederInterface
{
    public function run(SeedContext $context): void
    {
        CustomerFactory::new($context->fake())->count(3)->create($context->connection());
        $context->afterCommit(static function (): void {
            echo "Seeder callback: runs only after the seeding transaction commits.\n";
        });
    }
}

$registry = new ConnectionRegistry(new ConnectionFactory(['default' => ConnectionConfig::sqlite(':memory:')]));

try {
    $connection = $registry->connection();
    $schema = new SchemaBuilder($connection);
    $schema->create('customers', static function (Blueprint $table): void {
        $table->id();
        $table->string('name');
        $table->string('email')->unique();
        $table->string('document', 14)->nullable();
        $table->string('phone', 20)->nullable();
        $table->timestamps();
    });
    echo 'Created table customers: ', $schema->hasTable('customers') ? 'yes' : 'no', "\n";

    $transactions = $registry->transactions();
    $ran = (new SeederRunner($transactions, new FakeData('demo')))->run(DemoSeeder::class);
    echo 'Seeders that ran: ', implode(', ', $ran), "\n";

    $transactions->transaction(static function (Connection $db) use ($transactions): void {
        $db->table('customers')->where('id', '=', 1)->update(['name' => 'Cliente Fictício']);
        $transactions->afterCommit(static function (): void {
            echo "Outer callback: the rename was committed.\n";
        });

        try {
            $transactions->transaction(static function (Connection $db): void {
                $db->table('customers')->delete(); // refused by DataLayer: a delete needs a WHERE clause
            });
        } catch (Throwable) {
            echo "Inner level failed and was rolled back to its savepoint; the outer level continues.\n";
        }

        try {
            $transactions->transaction(static function (Connection $db) use ($transactions): void {
                $db->table('customers')->where('id', '=', 2)->delete();
                $transactions->afterCommit(static function (): void {
                    echo "This line never prints: its savepoint rolled back.\n";
                });

                throw new RuntimeException('synthetic failure');
            });
        } catch (RuntimeException) {
        }
    });

    $rows = $connection->table('customers')->select('id', 'name', 'email', 'document')->orderBy('id')->get();
    $text = static fn (mixed $value): string => is_scalar($value) ? (string) $value : '-';
    foreach ($rows as $row) {
        echo sprintf("#%s %s <%s> %s\n", $text($row['id']), $text($row['name']), $text($row['email']), $text($row['document']));
    }
    echo 'Rows kept: ', count($rows), " (the deleted row was restored by its savepoint)\n";
} finally {
    $registry->close();
}
