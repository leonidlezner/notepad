<?php

declare(strict_types=1);

namespace Notebook\Tests;

use Notebook\UserRepository;

/**
 * Runs the app in a real `php -S` process (not in-process) to check what a client sees when things go wrong:
 * no PHP error text, no absolute paths, the security headers always present, and oversized bodies answered with 413.
 *
 * Each test starts its own server on a free port and stops it in tearDown().
 */
final class ErrorLeakServerTest extends DatabaseTestCase
{
    private const INI_FILE = __DIR__ . '/../php-dev.ini';
    private const FORBIDDEN_TEXT = ['Stack trace', 'PDOException', 'SQLSTATE', 'Warning', 'Fatal', 'Uncaught'];
    private const SECURITY_HEADERS = ['x-frame-options', 'x-content-type-options', 'referrer-policy', 'content-security-policy'];
    private const OVERSIZED_BYTES = 3 * 1024 * 1024;

    /** @var resource|null */
    private $process = null;
    private ?string $logFile = null;
    private int $port = 0;

    protected function tearDown(): void
    {
        $this->stopServer();
        parent::tearDown();
    }

    private function root(): string
    {
        return (string) realpath(__DIR__ . '/..');
    }

    private function freePort(): int
    {
        $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        $this->assertIsResource($server, "could not reserve a port: $errstr");
        $name = (string) stream_socket_get_name($server, false);
        fclose($server);
        return (int) substr($name, strrpos($name, ':') + 1);
    }

    /** @param array<string, string> $overrides DB settings that replace the test database settings */
    private function startServer(bool $withIni, array $overrides = []): void
    {
        if ($withIni) {
            $this->assertFileExists(self::INI_FILE, 'php-dev.ini must exist in the repo root');
        }
        $config = $GLOBALS['NOTEBOOK_TEST_DB_CONFIG'];
        $env = array_merge([
            'PATH' => (string) getenv('PATH'),
            'APP_ENV' => 'test',
            'DB_HOST' => $config['db_host'],
            'DB_PORT' => $config['db_port'],
            'DB_NAME' => $config['db_name'],
            'DB_USER' => $config['db_user'],
            'DB_PASS' => $config['db_pass'],
        ], $overrides);

        $command = [PHP_BINARY];
        if ($withIni) {
            array_push($command, '-c', self::INI_FILE);
        }
        $this->port = $this->freePort();
        array_push($command, '-S', "127.0.0.1:{$this->port}", '-t', 'public', 'public/router.php');

        $this->logFile = (string) tempnam(sys_get_temp_dir(), 'notebook-server-');
        $this->process = proc_open(
            $command,
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $this->logFile, 'a'], 2 => ['file', $this->logFile, 'a']],
            $pipes,
            $this->root(),
            $env,
        );
        $this->assertIsResource($this->process, 'could not start php -S');

        for ($attempt = 0; $attempt < 100; $attempt++) {
            $socket = @fsockopen('127.0.0.1', $this->port, $errno, $errstr, 0.2);
            if ($socket !== false) {
                fclose($socket);
                return;
            }
            usleep(50_000);
        }
        $this->fail("php -S did not start on port {$this->port}: " . (string) file_get_contents($this->logFile));
    }

    private function stopServer(): void
    {
        if (is_resource($this->process)) {
            proc_terminate($this->process);
            proc_close($this->process);
        }
        $this->process = null;
        if ($this->logFile !== null && is_file($this->logFile)) {
            unlink($this->logFile);
        }
        $this->logFile = null;
    }

    /**
     * Sends one HTTP/1.0 request over a plain socket and reads the whole response.
     *
     * @param array<string, string> $headers
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    private function send(string $method, string $path, array $headers = [], string $body = ''): array
    {
        $socket = fsockopen('127.0.0.1', $this->port, $errno, $errstr, 5);
        $this->assertIsResource($socket, "could not connect: $errstr");
        stream_set_timeout($socket, 30);

        $head = "$method $path HTTP/1.0\r\nHost: 127.0.0.1\r\nConnection: close\r\n";
        foreach ($headers as $name => $value) {
            $head .= "$name: $value\r\n";
        }
        if ($body !== '' || in_array($method, ['POST', 'PUT', 'PATCH'], true)) {
            $head .= 'Content-Length: ' . strlen($body) . "\r\n";
        }
        $payload = $head . "\r\n" . $body;

        $written = 0;
        while ($written < strlen($payload)) {
            $chunk = @fwrite($socket, substr($payload, $written, 65536));
            if ($chunk === false || $chunk === 0) {
                break; // the server may answer and close before the whole body is read
            }
            $written += $chunk;
        }
        $raw = (string) stream_get_contents($socket);
        fclose($socket);

        [$head, $responseBody] = array_pad(explode("\r\n\r\n", $raw, 2), 2, '');
        $lines = explode("\r\n", $head);
        $status = preg_match('#^HTTP/\d\.\d (\d{3})#', $lines[0], $m) ? (int) $m[1] : 0;
        $responseHeaders = [];
        foreach (array_slice($lines, 1) as $line) {
            if (str_contains($line, ':')) {
                [$name, $value] = explode(':', $line, 2);
                $responseHeaders[strtolower(trim($name))] = trim($value);
            }
        }
        return ['status' => $status, 'headers' => $responseHeaders, 'body' => $responseBody];
    }

    private function assertSecurityHeaders(array $response): void
    {
        foreach (self::SECURITY_HEADERS as $header) {
            $this->assertArrayHasKey($header, $response['headers'], "$header must be present even on an error");
        }
    }

    private function assertNoLeak(array $response): void
    {
        $this->assertStringNotContainsString($this->root(), $response['body'], 'absolute path leaked');
        foreach (self::FORBIDDEN_TEXT as $text) {
            $this->assertStringNotContainsString($text, $response['body'], "'$text' leaked in the response body");
        }
    }

    /** Points the app at a port where nothing listens, so the bootstrap (DB connect) fails. */
    private function closedDbPort(): string
    {
        return (string) $this->freePort();
    }

    private function assertBootstrapFailureIsSafe(bool $withIni): void
    {
        $this->startServer($withIni, ['DB_PORT' => $this->closedDbPort()]);

        $api = $this->send('GET', '/api/tree/');
        $this->assertSame(500, $api['status'], $api['body']);
        $this->assertStringContainsString('application/json', $api['headers']['content-type'] ?? '');
        $this->assertSame(['error' => 'internal error'], json_decode($api['body'], true));
        $this->assertSecurityHeaders($api);
        $this->assertNoLeak($api);

        $page = $this->send('GET', '/');
        $this->assertSame(500, $page['status'], $page['body']);
        $this->assertStringContainsString('text/plain', $page['headers']['content-type'] ?? '');
        $this->assertSecurityHeaders($page);
        $this->assertNoLeak($page);
    }

    public function testBootstrapFailureAnswersSafeJsonErrorWithSecurityHeaders(): void
    {
        $this->assertBootstrapFailureIsSafe(withIni: true);
    }

    public function testBootstrapFailureWithoutIniFileStillHidesErrors(): void
    {
        $this->assertBootstrapFailureIsSafe(withIni: false);
    }

    /** @return array{cookie: string, csrf: string} a real login over HTTP as alice */
    private function loginOverHttp(): array
    {
        (new UserRepository($this->pdo))->create('alice', 'secret-pass');

        $page = $this->send('GET', '/accounts/login/');
        $this->assertSame(200, $page['status'], $page['body']);
        $cookie = $this->cookieFromHeader($page['headers']['set-cookie'] ?? '');
        $this->assertNotNull($cookie, 'login page must set a session cookie');
        preg_match('/name="csrf_token"[^>]*value="([^"]*)"/', $page['body'], $m);
        $form = http_build_query(['username' => 'alice', 'password' => 'secret-pass', 'csrf_token' => $m[1] ?? '']);

        $login = $this->send('POST', '/accounts/login/', [
            'Content-Type' => 'application/x-www-form-urlencoded',
            'Cookie' => "session=$cookie",
        ], $form);
        $this->assertSame(302, $login['status'], $login['body']);
        $cookie = $this->cookieFromHeader($login['headers']['set-cookie'] ?? '') ?? $cookie;

        $stmt = $this->pdo->prepare('SELECT csrf_token FROM sessions WHERE id = ?');
        $stmt->execute([hash('sha256', $cookie)]);
        return ['cookie' => $cookie, 'csrf' => (string) $stmt->fetchColumn()];
    }

    private function cookieFromHeader(string $setCookie): ?string
    {
        return preg_match('/(?:^|[;\s,])session=([0-9a-f]{64})(?:;|$)/', $setCookie, $m) ? $m[1] : null;
    }

    public function testOversizedExcalidrawBodyIsRejectedWith413(): void
    {
        $this->startServer(withIni: true);
        $session = $this->loginOverHttp();
        $body = '{"title":"board","type":"excalidraw","body":"' . str_repeat('a', self::OVERSIZED_BYTES) . '"}';

        $response = $this->send('POST', '/api/notes/', [
            'Content-Type' => 'application/json',
            'Cookie' => "session={$session['cookie']}",
            'X-CSRF-Token' => $session['csrf'],
        ], $body);

        $this->assertSame(413, $response['status'], substr($response['body'], 0, 300));
        $this->assertSame(['error' => 'request too large'], json_decode($response['body'], true));
    }

    public function testOversizedLibraryBodyIsRejectedWith413(): void
    {
        $this->startServer(withIni: true);
        $session = $this->loginOverHttp();
        $body = '{"libraryItems":[{"id":"big","elements":[],"pad":"' . str_repeat('a', self::OVERSIZED_BYTES) . '"}]}';

        $response = $this->send('PUT', '/api/library/', [
            'Content-Type' => 'application/json',
            'Cookie' => "session={$session['cookie']}",
            'X-CSRF-Token' => $session['csrf'],
        ], $body);

        $this->assertSame(413, $response['status'], substr($response['body'], 0, 300));
        $this->assertSame(['error' => 'request too large'], json_decode($response['body'], true));
        $this->assertSecurityHeaders($response);
    }

    public function testOversizedBodyIsRejectedWith413JsonAndSecurityHeaders(): void
    {
        $this->startServer(withIni: true);
        $session = $this->loginOverHttp();
        $body = '{"title":"big","body":"' . str_repeat('a', self::OVERSIZED_BYTES) . '"}';

        $response = $this->send('POST', '/api/notes/', [
            'Content-Type' => 'application/json',
            'Cookie' => "session={$session['cookie']}",
            'X-CSRF-Token' => $session['csrf'],
        ], $body);

        $this->assertSame(413, $response['status'], substr($response['body'], 0, 300));
        $this->assertSame(['error' => 'request too large'], json_decode($response['body'], true));
        $this->assertSecurityHeaders($response);
        $this->assertStringNotContainsString('Warning', $response['body']);
        $this->assertStringNotContainsString('Content-Length', $response['body']);
    }

    public function testNormalRequestsStillWorkThroughTheServer(): void
    {
        $this->startServer(withIni: true);
        $session = $this->loginOverHttp();

        $page = $this->send('GET', '/accounts/login/');
        $this->assertSame(200, $page['status']);
        $this->assertSecurityHeaders($page);

        $tree = $this->send('GET', '/api/tree/', ['Cookie' => "session={$session['cookie']}"]);
        $this->assertSame(200, $tree['status'], $tree['body']);
        $this->assertSecurityHeaders($tree);
        $this->assertIsArray(json_decode($tree['body'], true));
    }
}
