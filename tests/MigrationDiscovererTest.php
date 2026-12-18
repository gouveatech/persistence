<?php

declare(strict_types=1);

namespace GouveaTech\Persistence\Tests;

use GouveaTech\Persistence\Exception\MigrationDiscoveryException;
use GouveaTech\Persistence\Migration\MigrationDiscoverer;
use GouveaTech\Persistence\Tests\Support\PersistenceTestCase;
use RuntimeException;

final class MigrationDiscovererTest extends PersistenceTestCase
{
    public function test_discovers_php_migrations_when_directory_contains_square_brackets(): void
    {
        $directory = $this->nestedMigrationDirectory('releases[1]/migrations');
        $this->writeMigration($directory, '20261218060101', 'create_probe', [], []);

        self::assertSame(
            ['20261218060101_create_probe'],
            array_map(
                static fn ($migration): string => $migration->id,
                (new MigrationDiscoverer())->discover($directory),
            ),
        );
    }

    public function test_treats_asterisk_and_question_mark_directory_names_literally_where_supported(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            self::markTestSkipped('Windows does not permit asterisk or question mark in directory names.');
        }

        foreach ([['*', 'releases-other'], ['?', 'releases1']] as [$wildcard, $decoy]) {
            $directory = $this->nestedMigrationDirectory('releases' . $wildcard . '/migrations');
            $decoyDirectory = $this->nestedMigrationDirectory($decoy . '/migrations');
            $this->writeMigration($directory, '20261218060102', 'target_probe', [], []);
            $this->writeMigration($decoyDirectory, '20261218060103', 'decoy_probe', [], []);

            self::assertSame(
                ['20261218060102_target_probe'],
                array_map(
                    static fn ($migration): string => $migration->id,
                    (new MigrationDiscoverer())->discover($directory),
                ),
            );
        }
    }

    public function test_empty_migration_directory_is_valid(): void
    {
        self::assertSame([], (new MigrationDiscoverer())->discover($this->migrationDirectory()));
    }

    public function test_missing_migration_directory_is_rejected(): void
    {
        $this->expectException(MigrationDiscoveryException::class);

        (new MigrationDiscoverer())->discover($this->temporaryRoot . DIRECTORY_SEPARATOR . 'missing');
    }

    public function test_file_path_cannot_be_used_as_migration_directory(): void
    {
        $path = $this->temporaryRoot . DIRECTORY_SEPARATOR . 'not-a-directory';
        self::assertNotFalse(file_put_contents($path, 'synthetic'));
        $this->expectException(MigrationDiscoveryException::class);

        (new MigrationDiscoverer())->discover($path);
    }

    public function test_unreadable_migration_directory_is_reported_when_platform_provides_one(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            self::markTestSkipped('A portable unreadable-directory fixture is not available on Windows without changing ACLs.');
        }

        $directory = '/root';
        if (!is_dir($directory) || is_readable($directory)) {
            self::markTestSkipped('The Linux runner does not expose an unreadable directory fixture.');
        }
        $this->expectException(MigrationDiscoveryException::class);

        (new MigrationDiscoverer())->discover($directory);
    }

    public function test_rejects_symbolic_link_migrations_on_linux(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            self::markTestSkipped('Symbolic-link validation is exercised on Linux CI.');
        }

        $directory = $this->migrationDirectory();
        $outsideDirectory = $this->nestedMigrationDirectory('outside');
        $target = $this->writeMigration($outsideDirectory, '20261218060104', 'link_target', [], []);
        $link = $directory . DIRECTORY_SEPARATOR . '20261218060104_link_target.php';
        self::assertTrue(symlink($target, $link), 'The Linux test runner must be able to create a symbolic link.');
        $this->expectException(MigrationDiscoveryException::class);

        (new MigrationDiscoverer())->discover($directory);
    }

    private function nestedMigrationDirectory(string $relativePath): string
    {
        $directory = $this->temporaryRoot . DIRECTORY_SEPARATOR
            . str_replace('/', DIRECTORY_SEPARATOR, $relativePath);
        if (!mkdir($directory, 0777, true) && !is_dir($directory)) {
            throw new RuntimeException('A nested temporary migration directory could not be created.');
        }

        return $directory;
    }
}
