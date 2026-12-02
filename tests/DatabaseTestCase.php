<?php

declare(strict_types=1);

namespace Notebook\Tests;

use Notebook\Database;
use Notebook\Migrator;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Base class for tests that touch MySQL.
 *
 * - Connects to the test database (DB_TEST_NAME) through Notebook\Database.
 * - Runs Notebook\Migrator once per PHP process against migrations/.
 * - Truncates every table (except schema_migrations) before each test,
 *   with FOREIGN_KEY_CHECKS disabled.
 */
abstract class DatabaseTestCase extends TestCase
{
    protected PDO $pdo;

    private static bool $migrated = false;

    protected function setUp(): void
    {
        parent::setUp();

        $config = $GLOBALS['NOTEBOOK_TEST_DB_CONFIG'];
        $this->pdo = Database::connect($config);

        if (!self::$migrated) {
            (new Migrator($this->pdo, self::migrationsDir()))->run();
            self::$migrated = true;
        }

        $this->truncateAllTables();
    }

    protected function tearDown(): void
    {
        // PHPUnit keeps finished test objects alive; release the connection so MySQL's connection limit isn't hit.
        unset($this->pdo);
        // App, router and controllers reference each other, so only the cycle collector frees the connection.
        gc_collect_cycles();
        parent::tearDown();
    }

    protected static function migrationsDir(): string
    {
        return realpath(__DIR__ . '/../migrations');
    }

    private function truncateAllTables(): void
    {
        $stmt = $this->pdo->query(
            "SELECT TABLE_NAME FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE'
               AND TABLE_NAME <> 'schema_migrations'"
        );
        $tables = $stmt->fetchAll(PDO::FETCH_COLUMN);

        $this->pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        try {
            foreach ($tables as $table) {
                $this->pdo->exec('TRUNCATE TABLE `' . str_replace('`', '``', $table) . '`');
            }
        } finally {
            $this->pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
        }
    }
}
