<?php

declare(strict_types=1);

namespace Notebook\Tests;

use Notebook\Database;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;

final class DatabaseTest extends TestCase
{
    public function testConnectReturnsPdoWithRequiredOptions(): void
    {
        $pdo = Database::connect($GLOBALS['NOTEBOOK_TEST_DB_CONFIG']);

        $this->assertInstanceOf(PDO::class, $pdo);
        $this->assertSame(PDO::ERRMODE_EXCEPTION, $pdo->getAttribute(PDO::ATTR_ERRMODE));
        $this->assertSame(PDO::FETCH_ASSOC, $pdo->getAttribute(PDO::ATTR_DEFAULT_FETCH_MODE));
        $this->assertFalse($pdo->getAttribute(PDO::ATTR_EMULATE_PREPARES));
    }

    public function testConnectUsesUtf8mb4(): void
    {
        $pdo = Database::connect($GLOBALS['NOTEBOOK_TEST_DB_CONFIG']);

        $charset = $pdo->query('SELECT @@character_set_connection')->fetchColumn();

        $this->assertSame('utf8mb4', $charset);
    }

    public function testConnectSetsUtcTimeZone(): void
    {
        $pdo = Database::connect($GLOBALS['NOTEBOOK_TEST_DB_CONFIG']);

        $this->assertSame('+00:00', $pdo->query('SELECT @@session.time_zone')->fetchColumn());
    }

    public function testConnectUsesConfiguredDatabase(): void
    {
        $config = $GLOBALS['NOTEBOOK_TEST_DB_CONFIG'];
        $pdo = Database::connect($config);

        $this->assertSame($config['db_name'], $pdo->query('SELECT DATABASE()')->fetchColumn());
    }

    public function testConnectWithWrongPasswordThrows(): void
    {
        $config = $GLOBALS['NOTEBOOK_TEST_DB_CONFIG'];
        $config['db_pass'] = 'definitely-wrong-' . bin2hex(random_bytes(4));

        $this->expectException(PDOException::class);
        Database::connect($config);
    }
}
