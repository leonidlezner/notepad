<?php

declare(strict_types=1);

namespace Notebook\Tests;

use Notebook\Config;
use PHPUnit\Framework\TestCase;

final class ConfigTest extends TestCase
{
    private string $file;

    /** @var list<string> */
    private array $touchedEnv = ['APP_ENV', 'DB_HOST', 'DB_PORT', 'DB_NAME', 'DB_USER', 'DB_PASS', 'TRUST_PROXY'];

    /** @var array<string, string|false> */
    private array $savedEnv = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach ($this->touchedEnv as $key) {
            $this->savedEnv[$key] = getenv($key);
            putenv($key);
        }
        $this->file = tempnam(sys_get_temp_dir(), 'envtest');
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
        foreach ($this->savedEnv as $key => $value) {
            if ($value === false) {
                putenv($key);
            } else {
                putenv("$key=$value");
            }
        }
        parent::tearDown();
    }

    public function testParsesKeyValuePairsIntoConfigArray(): void
    {
        file_put_contents($this->file, <<<ENV
            APP_ENV=development
            DB_HOST=db.local
            DB_PORT=3307
            DB_NAME=notebook
            DB_USER=alice
            DB_PASS=secret
            ENV);

        $config = Config::fromEnv($this->file);

        $this->assertSame('development', $config['app_env']);
        $this->assertSame('db.local', $config['db_host']);
        $this->assertSame('3307', (string) $config['db_port']);
        $this->assertSame('notebook', $config['db_name']);
        $this->assertSame('alice', $config['db_user']);
        $this->assertSame('secret', $config['db_pass']);
    }

    public function testIgnoresBlankLinesAndComments(): void
    {
        file_put_contents($this->file, "# a comment\n\nDB_HOST=from-file\n   # indented comment\n\nDB_NAME=notebook\n");

        $config = Config::fromEnv($this->file);

        $this->assertSame('from-file', $config['db_host']);
        $this->assertSame('notebook', $config['db_name']);
    }

    public function testValueMayContainEqualsSign(): void
    {
        file_put_contents($this->file, "DB_PASS=abc=def==\n");

        $config = Config::fromEnv($this->file);

        $this->assertSame('abc=def==', $config['db_pass']);
    }

    public function testTrustProxyDefaultsToZero(): void
    {
        file_put_contents($this->file, "DB_HOST=db.local\n");

        $config = Config::fromEnv($this->file);

        $this->assertSame('0', $config['trust_proxy']);
    }

    public function testTrustProxyFromEnvFile(): void
    {
        file_put_contents($this->file, "TRUST_PROXY=1\n");

        $this->assertSame('1', Config::fromEnv($this->file)['trust_proxy']);
    }

    public function testTrustProxyFromEnvironmentOverridesFile(): void
    {
        file_put_contents($this->file, "TRUST_PROXY=0\n");
        putenv('TRUST_PROXY=1');

        $this->assertSame('1', Config::fromEnv($this->file)['trust_proxy']);
    }

    public function testEnvExampleTurnsTrustProxyOff(): void
    {
        $example = file((__DIR__ . '/../.env.example'), FILE_IGNORE_NEW_LINES);

        $this->assertContains('TRUST_PROXY=0', $example);
    }

    public function testEnvironmentVariablesOverrideFileValues(): void
    {
        file_put_contents($this->file, "DB_HOST=from-file\nDB_PASS=file-pass\n");
        putenv('DB_HOST=from-env');

        $config = Config::fromEnv($this->file);

        $this->assertSame('from-env', $config['db_host']);
        $this->assertSame('file-pass', $config['db_pass']);
    }
}
