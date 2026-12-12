<?php

declare(strict_types=1);

namespace Notebook\Tests;

/**
 * Runs a node driver from tests/js/ with a JSON input on stdin and returns its JSON output. The test is skipped when
 * node is missing. A non-zero exit fails with the driver's stderr. $timeout (seconds) makes a hanging driver fail
 * instead of blocking the run; without it the driver is waited for.
 */
trait RunsNode
{
    private static ?bool $nodeAvailable = null;

    protected function requireNode(): void
    {
        if (!self::nodeAvailable()) {
            self::markTestSkipped('node is not installed');
        }
    }

    /** @return mixed the decoded JSON the driver printed */
    protected function node(string $driver, mixed $input = null, ?int $timeout = null): mixed
    {
        $this->requireNode();
        $process = proc_open(
            ['node', __DIR__ . '/js/' . $driver],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        fwrite($pipes[0], json_encode($input, JSON_THROW_ON_ERROR));
        fclose($pipes[0]);
        if ($timeout === null) {
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $exit = proc_close($process);
        } else {
            stream_set_blocking($pipes[1], false);
            stream_set_blocking($pipes[2], false);
            $stdout = '';
            $stderr = '';
            $deadline = microtime(true) + $timeout;
            do {
                $status = proc_get_status($process);
                $stdout .= stream_get_contents($pipes[1]);
                $stderr .= stream_get_contents($pipes[2]);
                if ($status['running'] && microtime(true) > $deadline) {
                    proc_terminate($process, 9);
                    proc_close($process);
                    self::fail("node did not finish within $timeout seconds (infinite loop in the module?)");
                }
                if ($status['running']) {
                    usleep(2000);
                }
            } while ($status['running']);
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($process);
            $exit = $status['exitcode'];
        }
        self::assertSame(0, $exit, "node failed: $stderr");
        return json_decode((string) $stdout, true, 512, JSON_THROW_ON_ERROR);
    }

    private static function nodeAvailable(): bool
    {
        if (self::$nodeAvailable === null) {
            exec('command -v node 2>/dev/null', $out, $code);
            self::$nodeAvailable = $code === 0;
        }
        return self::$nodeAvailable;
    }
}
