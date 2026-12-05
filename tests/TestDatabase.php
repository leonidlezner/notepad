<?php

declare(strict_types=1);

namespace Notebook\Tests;

use PDO;

/**
 * Empties the test database between tests. TRUNCATE is a slow DDL statement in MySQL, so only tables with an
 * AUTO_INCREMENT column that hold rows are truncated (their counter must restart at 1); other tables with rows
 * are cleared with DELETE and empty tables are skipped.
 */
final class TestDatabase
{
    /** @var array<string, bool>|null table name => has an AUTO_INCREMENT column */
    private static ?array $tables = null;

    public static function reset(PDO $pdo): void
    {
        self::$tables ??= self::describe($pdo);
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        try {
            foreach (self::$tables as $table => $autoIncrement) {
                $name = '`' . str_replace('`', '``', $table) . '`';
                if ($pdo->query("SELECT 1 FROM $name LIMIT 1")->fetchColumn() === false) {
                    continue;
                }
                $pdo->exec(($autoIncrement ? 'TRUNCATE TABLE ' : 'DELETE FROM ') . $name);
            }
        } finally {
            $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
        }
    }

    /** @return array<string, bool> */
    private static function describe(PDO $pdo): array
    {
        $tables = [];
        $stmt = $pdo->query(
            "SELECT t.TABLE_NAME AS name,
                    EXISTS (SELECT 1 FROM information_schema.COLUMNS c
                            WHERE c.TABLE_SCHEMA = t.TABLE_SCHEMA AND c.TABLE_NAME = t.TABLE_NAME AND c.EXTRA LIKE '%auto_increment%') AS ai
             FROM information_schema.TABLES t
             WHERE t.TABLE_SCHEMA = DATABASE() AND t.TABLE_TYPE = 'BASE TABLE' AND t.TABLE_NAME <> 'schema_migrations'"
        );
        foreach ($stmt->fetchAll() as $row) {
            $tables[(string) $row['name']] = (bool) $row['ai'];
        }
        return $tables;
    }
}
