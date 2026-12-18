<?php

declare(strict_types=1);

use GouveaTech\DataLayer\Connection;
use GouveaTech\Persistence\Migration\MigrationInterface;

return new class implements MigrationInterface {
    public function up(Connection $connection): void
    {
        $connection->executeStatement(
            'CREATE TABLE notes (id INTEGER PRIMARY KEY, body VARCHAR(255) NOT NULL)',
        );
    }

    public function down(Connection $connection): void
    {
        $connection->executeStatement('DROP TABLE IF EXISTS notes');
    }
};
