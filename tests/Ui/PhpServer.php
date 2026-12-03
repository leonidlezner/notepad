<?php

declare(strict_types=1);

namespace Notebook\Tests\Ui;

/** A `php -S` process serving public/ through router.php against the test database. */
final class PhpServer
{
    public readonly int $port;
    public readonly string $url;

    /** @var resource|null */
    private $process = null;
    private int $pid = 0;
    private string $logPath;

    public function __construct()
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        if ($socket === false) {
            throw new \RuntimeException('No free port: ' . $error);
        }
        $this->port = (int) substr(strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);
        $this->url = 'http://127.0.0.1:' . $this->port;
        $this->logPath = tempnam(sys_get_temp_dir(), 'php-server-');
    }

    public function start(int $timeoutSeconds = 15): void
    {
        $root = dirname(__DIR__, 2);
        $env = getenv();
        $env['DB_NAME'] = $GLOBALS['NOTEBOOK_TEST_DB_CONFIG']['db_name'];
        $env['PHP_CLI_SERVER_WORKERS'] = '4';
        $this->process = proc_open(
            [PHP_BINARY, '-c', $root . '/php-dev.ini', '-S', '127.0.0.1:' . $this->port, '-t', $root . '/public', $root . '/public/router.php'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $this->logPath, 'a'], 2 => ['file', $this->logPath, 'a']],
            $pipes,
            $root,
            $env,
        );
        if (!is_resource($this->process)) {
            throw new \RuntimeException('Could not start php -S');
        }
        $this->pid = (int) proc_get_status($this->process)['pid'];

        $deadline = microtime(true) + $timeoutSeconds;
        while (microtime(true) < $deadline) {
            if (!proc_get_status($this->process)['running']) {
                throw new \RuntimeException("php -S exited early:\n" . $this->log());
            }
            $conn = @fsockopen('127.0.0.1', $this->port, $errno, $error, 1);
            if ($conn !== false) {
                fclose($conn);
                return;
            }
            usleep(100000);
        }
        $this->stop();
        throw new \RuntimeException("php -S did not answer within {$timeoutSeconds}s:\n" . $this->log());
    }

    public function log(): string
    {
        return (string) @file_get_contents($this->logPath);
    }

    public function stop(): void
    {
        if ($this->process !== null) {
            // php -S forks workers: kill the children first, then the master.
            exec('pkill -TERM -P ' . $this->pid . ' 2>/dev/null');
            proc_terminate($this->process, SIGTERM);
            $deadline = microtime(true) + 5;
            while (proc_get_status($this->process)['running'] && microtime(true) < $deadline) {
                usleep(50000);
            }
            if (proc_get_status($this->process)['running']) {
                exec('pkill -KILL -P ' . $this->pid . ' 2>/dev/null');
                proc_terminate($this->process, SIGKILL);
            }
            proc_close($this->process);
            $this->process = null;
        }
        @unlink($this->logPath);
    }
}
