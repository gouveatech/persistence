<?php

declare(strict_types=1);

namespace GouveaTech\Persistence\Migration;

use DateTimeImmutable;
use FilesystemIterator;
use GouveaTech\Persistence\Exception\MigrationDiscoveryException;
use SplFileInfo;
use Throwable;

/** Loads explicitly named PHP migration files in deterministic version order. */
final class MigrationDiscoverer
{
    /**
     * @return list<DiscoveredMigration>
     */
    public function discover(string $directory): array
    {
        $root = realpath($directory);
        if ($root === false || !is_dir($root)) {
            throw new MigrationDiscoveryException('The migration directory does not exist.');
        }

        $files = [];
        try {
            $iterator = new FilesystemIterator($root, FilesystemIterator::SKIP_DOTS);
            foreach ($iterator as $entry) {
                if (!$entry instanceof SplFileInfo || $entry->getExtension() !== 'php') {
                    continue;
                }
                if (!$entry->isFile() && !$entry->isLink()) {
                    continue;
                }

                $files[] = $entry->getPathname();
            }
        } catch (Throwable $failure) {
            throw new MigrationDiscoveryException('The migration directory could not be read.', 0, $failure);
        }
        sort($files, SORT_STRING);

        $migrations = [];
        $rootPrefix = rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        foreach ($files as $file) {
            $filename = basename($file);
            if (preg_match('/\A(?<id>(?<timestamp>[0-9]{14}_[a-z][a-z0-9_]{0,175}))\.php\z/D', $filename, $matches) !== 1) {
                throw new MigrationDiscoveryException('Migration files must use YYYYMMDDHHMMSS_description.php names.');
            }

            $timestamp = substr($matches['timestamp'], 0, 14);
            $parsed = DateTimeImmutable::createFromFormat('!YmdHis', $timestamp);
            $dateErrors = DateTimeImmutable::getLastErrors();
            if ($parsed === false || ($dateErrors !== false && ($dateErrors['warning_count'] > 0 || $dateErrors['error_count'] > 0))) {
                throw new MigrationDiscoveryException('Migration versions must contain a valid UTC date and time.');
            }

            if (is_link($file)) {
                throw new MigrationDiscoveryException('Migration files cannot be symbolic links.');
            }
            $resolved = realpath($file);
            if ($resolved === false || !str_starts_with($resolved, $rootPrefix) || !is_file($resolved)) {
                throw new MigrationDiscoveryException('A migration file resolves outside the configured directory.');
            }

            $checksum = hash_file('sha256', $resolved);
            if (!is_string($checksum)) {
                throw new MigrationDiscoveryException('A migration file could not be checksummed.');
            }

            try {
                $migration = require $resolved;
            } catch (Throwable $failure) {
                throw new MigrationDiscoveryException("Migration '{$matches['id']}' could not be loaded.", 0, $failure);
            }
            if (!$migration instanceof MigrationInterface) {
                throw new MigrationDiscoveryException("Migration '{$matches['id']}' must return a MigrationInterface instance.");
            }

            $migrations[] = new DiscoveredMigration($matches['id'], $checksum, $migration);
        }

        usort($migrations, static fn (DiscoveredMigration $left, DiscoveredMigration $right): int => strcmp($left->id, $right->id));

        return $migrations;
    }
}
