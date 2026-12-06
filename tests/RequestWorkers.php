<?php

declare(strict_types=1);

namespace Notebook\Tests;

/**
 * Runs API requests in separate PHP processes (tests/Support/request_worker.php), so a request can really wait
 * on a MySQL lock held by the test's own connection. Use in an ApiTestCase; call releaseWorkers() in tearDown().
 */
trait RequestWorkers
{
    private const WORKER = __DIR__ . '/Support/request_worker.php';

    /** @var list<array{proc: ?resource, out: string, err: string}> */
    private array $workers = [];

    /** @var list<string> */
    private array $tempFiles = [];

    /** Kills unfinished workers and deletes temp files. */
    private function releaseWorkers(): void
    {
        foreach (array_keys($this->workers) as $index) {
            $proc = $this->workers[$index]['proc'];
            if ($proc !== null) {
                if (proc_get_status($proc)['running']) {
                    proc_terminate($proc, 9);
                }
                proc_close($proc);
                $this->workers[$index]['proc'] = null;
            }
        }
        foreach ($this->tempFiles as $path) {
            @unlink($path);
        }
        $this->workers = [];
        $this->tempFiles = [];
    }

    /** Starts one API request as $user in a separate PHP process. Returns the worker index. */
    private function startRequest(string $method, string $path, ?array $data, string $user = 'alice'): int
    {
        $spec = [
            'config' => $GLOBALS['NOTEBOOK_TEST_DB_CONFIG'],
            'method' => $method,
            'path' => $path,
            'body' => $data === null ? '' : (string) json_encode($data),
            'cookie' => $this->cookieOf($user),
            'csrf' => $this->csrfOf($user),
        ];
        $specFile = $this->workerTempFile((string) json_encode($spec));
        $out = $this->workerTempFile('');
        $err = $this->workerTempFile('');
        $proc = proc_open(
            [PHP_BINARY, self::WORKER, $specFile],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $out, 'w'], 2 => ['file', $err, 'w']],
            $pipes,
        );
        $this->assertIsResource($proc, 'could not start the request worker');
        $this->workers[] = ['proc' => $proc, 'out' => $out, 'err' => $err];
        return array_key_last($this->workers);
    }

    private function workerRunning(int $index): bool
    {
        $proc = $this->workers[$index]['proc'];
        return $proc !== null && proc_get_status($proc)['running'];
    }

    /** @return array{status: ?int, body: string, stderr: string}|null null while still running after $seconds */
    private function waitForWorker(int $index, float $seconds): ?array
    {
        $deadline = microtime(true) + $seconds;
        while ($this->workerRunning($index)) {
            if (microtime(true) >= $deadline) {
                return null;
            }
            usleep(50000);
        }
        $worker = $this->workers[$index];
        if ($worker['proc'] !== null) {
            proc_close($worker['proc']);
            $this->workers[$index]['proc'] = null;
        }
        $decoded = json_decode((string) file_get_contents($worker['out']), true);
        return [
            'status' => is_array($decoded) ? $decoded['status'] : null,
            'body' => is_array($decoded) ? $decoded['body'] : '',
            'stderr' => (string) file_get_contents($worker['err']),
        ];
    }

    private function workerTempFile(string $contents): string
    {
        $path = tempnam(sys_get_temp_dir(), 'request-worker-');
        file_put_contents($path, $contents);
        $this->tempFiles[] = $path;
        return $path;
    }
}
