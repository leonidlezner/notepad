<?php

declare(strict_types=1);

namespace Notebook\Tests\Ui;

use Notebook\Database;
use Notebook\Migrator;
use PDO;

/** One shared PDO connection to the test database for the UI tests. */
final class Db
{
    private static ?PDO $pdo = null;

    private static bool $migrated = false;

    public static function pdo(): PDO
    {
        if (self::$pdo === null) {
            self::$pdo = Database::connect($GLOBALS['NOTEBOOK_TEST_DB_CONFIG']);
        }
        if (!self::$migrated) {
            (new Migrator(self::$pdo, __DIR__ . '/../../migrations'))->run();
            self::$migrated = true;
        }
        return self::$pdo;
    }

    public static function truncateAll(): void
    {
        $pdo = self::pdo();
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        try {
            $tables = $pdo->query(
                "SELECT table_name AS t FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name <> 'schema_migrations'"
            )->fetchAll(PDO::FETCH_COLUMN);
            foreach ($tables as $table) {
                $pdo->exec('TRUNCATE TABLE `' . $table . '`');
            }
        } finally {
            $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
        }
    }

    public static function nowUtc(): string
    {
        return (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s.u');
    }

    public static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
