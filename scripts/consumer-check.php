<?php

declare(strict_types=1);

/**
 * Installs the package as a consumer would: archives the committed HEAD with `git archive` (what GitHub serves
 * as the dist ZIP of a tag, honouring export-ignore), installs it in a temporary project without path or VCS
 * repositories, and runs every distributed example from the installed copy. Commit first: uncommitted changes
 * are not part of the archive. Usage: php scripts/consumer-check.php
 */

$root = dirname(__DIR__);
$work = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'gt-persistence-consumer-' . bin2hex(random_bytes(4));
if (!mkdir($work . DIRECTORY_SEPARATOR . 'app', 0700, true)) {
    fwrite(STDERR, "Could not create the consumer directory.\n");
    exit(2);
}

/**
 * @param list<string> $command
 * @return array{int, string}
 */
function runCommand(array $command, string $cwd): array
{
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd);
    if (!is_resource($process)) {
        fwrite(STDERR, 'Could not start: ' . $command[0] . "\n");
        exit(2);
    }
    $out = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return [proc_close($process), $out];
}

function failCheck(string $message, string $output = ''): never
{
    fwrite(STDERR, $message . "\n" . $output . "\n");
    exit(1);
}

function composerBinary(): string
{
    $names = PHP_OS_FAMILY === 'Windows' ? ['composer.bat', 'composer.cmd', 'composer.exe'] : ['composer'];
    foreach (explode(PATH_SEPARATOR, (string) getenv('PATH')) as $directory) {
        foreach ($names as $name) {
            $candidate = rtrim($directory, '/\\') . DIRECTORY_SEPARATOR . $name;
            if ($directory !== '' && is_file($candidate)) {
                return $candidate;
            }
        }
    }
    failCheck('Composer was not found on PATH.');
}

function removeTree(string $path): void
{
    if (is_link($path) || is_file($path)) {
        @unlink($path);

        return;
    }
    foreach (scandir($path) ?: [] as $entry) {
        if ($entry !== '.' && $entry !== '..') {
            removeTree($path . DIRECTORY_SEPARATOR . $entry);
        }
    }
    @rmdir($path);
}

$composer = composerBinary();
$zip = $work . DIRECTORY_SEPARATOR . 'persistence.zip';
[$code, $out] = runCommand(['git', 'archive', '--format=zip', '--prefix=persistence/', '--output=' . $zip, 'HEAD'], $root);
if ($code !== 0 || !is_file($zip)) {
    failCheck('git archive failed', $out);
}

$metadata = json_decode((string) file_get_contents($root . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);
if (!is_array($metadata)) {
    failCheck('composer.json is not an object');
}
$candidateVersion = '0.3.0';
// The examples also use the optional and development integrations (HTTP, MVC, BrazilianData), so the consumer
// installs them too. All GouveaTech dependencies resolve from stable Packagist releases.
$require = $metadata['require'];
$consumer = [
    'name' => 'consumer/persistence-check',
    'repositories' => [
        ['type' => 'package', 'package' => [
            'name' => $metadata['name'],
            'version' => $candidateVersion,
            'dist' => ['type' => 'zip', 'url' => $zip],
            'require' => $require,
            'autoload' => $metadata['autoload'],
        ]],
    ],
    'require' => ['gouveatech/persistence' => $candidateVersion],
    'minimum-stability' => 'stable',
    'prefer-stable' => true,
    'config' => ['allow-plugins' => false],
];
$developmentRequirements = $metadata['require-dev'] ?? [];
if (!is_array($developmentRequirements)) {
    failCheck('composer.json require-dev must be an object');
}
foreach ($developmentRequirements as $package => $constraint) {
    if (!is_string($package) || !is_string($constraint)) {
        failCheck('composer.json require-dev entries must be string constraints');
    }
    if (str_starts_with($package, 'gouveatech/')) {
        $consumer['require'][$package] = $constraint;
    }
}
file_put_contents($work . '/app/composer.json', json_encode($consumer, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
[$code, $out] = runCommand([$composer, 'install', '--no-interaction', '--no-progress', '--prefer-dist'], $work . '/app');
if ($code !== 0) {
    failCheck('consumer install failed', $out);
}

$installed = $work . '/app/vendor/gouveatech/persistence';
foreach (['src/Transaction/TransactionManager.php', 'src/Schema/SchemaBuilder.php', 'src/Factory/Factory.php', 'README.md', 'LICENSE', 'SECURITY.md'] as $expected) {
    if (!is_file($installed . '/' . $expected)) {
        failCheck('missing from the distributed package: ' . $expected);
    }
}
foreach (['tests', 'scripts', '.github', 'composer.lock', 'phpunit.xml.dist', 'phpstan.neon', 'docs/mission', 'vendor', '.phpunit.cache', '.gt-agentes'] as $unexpected) {
    if (file_exists($installed . '/' . $unexpected)) {
        failCheck('must not be distributed: ' . $unexpected);
    }
}

$examples = glob($installed . '/examples/*/bin/*.php') ?: [];
if ($examples === []) {
    failCheck('no examples were distributed');
}
foreach ($examples as $example) {
    [$code, $out] = runCommand([PHP_BINARY, $example], $work . '/app');
    if ($code !== 0) {
        failCheck('example failed from the installed package: ' . basename(dirname($example, 2)), $out);
    }
    echo 'ok  ', basename(dirname($example, 2)), PHP_EOL;
}

removeTree($work);
echo "consumer check passed\n";
