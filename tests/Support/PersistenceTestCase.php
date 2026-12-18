<?php

declare(strict_types=1);

namespace GouveaTech\Persistence\Tests\Support;

use GouveaTech\DataLayer\ConnectionConfig;
use GouveaTech\Persistence\Connection\ConnectionFactory;
use GouveaTech\Persistence\Connection\ConnectionRegistry;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use FilesystemIterator;
use SplFileInfo;

abstract class PersistenceTestCase extends TestCase
{
    protected string $temporaryRoot = '';

    protected function scalarCount(mixed $value): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && ctype_digit($value)) {
            return (int) $value;
        }

        throw new RuntimeException('A database COUNT query returned an invalid value.');
    }

    protected function setUp(): void
    {
        parent::setUp();
        $path = tempnam(sys_get_temp_dir(), 'gt-persistence-test-');
        if ($path === false) {
            throw new RuntimeException('A temporary test directory could not be allocated.');
        }
        if (!unlink($path) || !mkdir($path)) {
            throw new RuntimeException('A temporary test directory could not be initialized.');
        }
        $this->temporaryRoot = $path;
    }

    protected function tearDown(): void
    {
        $root = realpath($this->temporaryRoot);
        $temporary = realpath(sys_get_temp_dir());
        if ($root !== false && $temporary !== false
            && str_starts_with($root, rtrim($temporary, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR)
        ) {
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST,
            );
            foreach ($iterator as $item) {
                if (!$item instanceof SplFileInfo) {
                    continue;
                }
                if ($item->isDir() && !$item->isLink()) {
                    rmdir($item->getPathname());
                } else {
                    unlink($item->getPathname());
                }
            }
            rmdir($root);
        }
        parent::tearDown();
    }

    protected function sqliteRegistry(string $path = ':memory:'): ConnectionRegistry
    {
        return new ConnectionRegistry(new ConnectionFactory([
            'default' => ConnectionConfig::sqlite($path),
        ]));
    }

    protected function migrationDirectory(string $name = 'migrations'): string
    {
        $directory = $this->temporaryRoot . DIRECTORY_SEPARATOR . $name;
        if (!is_dir($directory) && !mkdir($directory)) {
            throw new RuntimeException('A temporary migration directory could not be created.');
        }

        return $directory;
    }

    /**
     * @param list<string> $upStatements
     * @param list<string> $downStatements
     */
    protected function writeMigration(
        string $directory,
        string $timestamp,
        string $name,
        array $upStatements,
        array $downStatements,
        bool $failAfterUp = false,
    ): string {
        $upCode = $this->statements($upStatements);
        if ($failAfterUp) {
            $upCode .= "\n        throw new RuntimeException('synthetic migration failure');";
        }
        $downCode = $this->statements($downStatements);
        $source = <<<'PHP'
<?php

declare(strict_types=1);

use GouveaTech\DataLayer\Connection;
use GouveaTech\Persistence\Migration\MigrationInterface;

return new class implements MigrationInterface {
    public function up(Connection $connection): void
    {
__UP__
    }

    public function down(Connection $connection): void
    {
__DOWN__
    }
};
PHP;
        $source = str_replace(['__UP__', '__DOWN__'], [$upCode, $downCode], $source);
        $path = $directory . DIRECTORY_SEPARATOR . $timestamp . '_' . $name . '.php';
        if (file_put_contents($path, $source) === false) {
            throw new RuntimeException('A temporary migration fixture could not be written.');
        }

        return $path;
    }

    /**
     * @param list<string> $statements
     */
    private function statements(array $statements): string
    {
        return implode(
            PHP_EOL,
            array_map(
                static fn (string $sql): string => '        $connection->executeStatement(' . var_export($sql, true) . ');',
                $statements,
            ),
        );
    }
}
