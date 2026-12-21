<?php

declare(strict_types=1);

namespace GouveaTech\Persistence\Tests\Integration;

use RuntimeException;

/** Starts tests/Integration/fixtures/worker.php processes in parallel and collects their JSON results. */
final class Workers
{
    /**
     * @param list<list<string>> $argumentLists
     * @return list<array<string, mixed>>
     */
    public static function runAll(array $argumentLists, int $timeoutSeconds = 60): array
    {
        $script = __DIR__ . DIRECTORY_SEPARATOR . 'fixtures' . DIRECTORY_SEPARATOR . 'worker.php';
        $processes = [];
        foreach ($argumentLists as $arguments) {
            $pipes = [];
            $process = proc_open(
                [PHP_BINARY, '-d', 'display_errors=stderr', $script, ...$arguments],
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
            );
            if (!is_resource($process)) {
                throw new RuntimeException('A worker process could not be started.');
            }
            fclose($pipes[0]);
            $processes[] = [$process, $pipes[1], $pipes[2]];
        }

        $deadline = time() + $timeoutSeconds;
        $results = [];
        foreach ($processes as [$process, $stdout, $stderr]) {
            $output = '';
            $errors = '';
            stream_set_blocking($stdout, false);
            stream_set_blocking($stderr, false);
            while (true) {
                $output .= (string) stream_get_contents($stdout);
                $errors .= (string) stream_get_contents($stderr);
                $status = proc_get_status($process);
                if (!$status['running']) {
                    $output .= (string) stream_get_contents($stdout);
                    $errors .= (string) stream_get_contents($stderr);
                    break;
                }
                if (time() > $deadline) {
                    proc_terminate($process);
                    throw new RuntimeException('A worker process timed out: ' . $errors);
                }
                usleep(20_000);
            }
            fclose($stdout);
            fclose($stderr);
            proc_close($process);

            $decoded = json_decode(trim($output), true);
            if (!is_array($decoded)) {
                throw new RuntimeException('A worker process failed: ' . trim($output . "\n" . $errors));
            }
            $result = [];
            foreach ($decoded as $key => $value) {
                $result[(string) $key] = $value;
            }
            if (($result['error'] ?? null) !== null) {
                throw new RuntimeException('A worker process reported an error: ' . json_encode($result));
            }
            $results[] = $result;
        }

        return $results;
    }
}
