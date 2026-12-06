<?php

declare(strict_types=1);

namespace Notebook;

use PDO;

/** Writes a whole database as SQL (schema and rows) without needing mysqldump. */
final class Backup
{
    private const ROWS_PER_INSERT = 100;

    public function __construct(private PDO $pdo)
    {
    }

    /** @param resource $out */
    public function dump($out): void
    {
        $this->pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
        $this->pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $this->pdo->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT');
        try {
            fwrite($out, "-- Notebook backup, " . gmdate('Y-m-d H:i:s') . " UTC\n");
            fwrite($out, "SET NAMES utf8mb4;\nSET time_zone = '+00:00';\nSET FOREIGN_KEY_CHECKS = 0;\n\n");
            foreach ($this->tables() as $table) {
                $this->dumpTable($out, $table);
            }
            fwrite($out, "SET FOREIGN_KEY_CHECKS = 1;\n");
        } finally {
            $this->pdo->exec('ROLLBACK');
            $this->pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
        }
    }

    /** @return list<string> */
    private function tables(): array
    {
        $statement = $this->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'");
        $names = $statement->fetchAll(PDO::FETCH_COLUMN);
        $statement->closeCursor();
        return array_values(array_map('strval', $names));
    }

    /** @param resource $out */
    private function dumpTable($out, string $table): void
    {
        $quoted = self::identifier($table);
        $statement = $this->query('SHOW CREATE TABLE ' . $quoted);
        $create = $statement->fetch(PDO::FETCH_NUM);
        $statement->closeCursor();
        if ($create === false) {
            throw new \RuntimeException('Cannot read the structure of ' . $table);
        }
        fwrite($out, 'DROP TABLE IF EXISTS ' . $quoted . ";\n" . $create[1] . ";\n\n");

        $rows = $this->query('SELECT * FROM ' . $quoted);
        $batch = [];
        while (($row = $rows->fetch(PDO::FETCH_NUM)) !== false) {
            $batch[] = '(' . implode(',', array_map($this->literal(...), $row)) . ')';
            if (count($batch) === self::ROWS_PER_INSERT) {
                fwrite($out, $this->insert($quoted, $batch));
                $batch = [];
            }
        }
        $rows->closeCursor();
        if ($batch !== []) {
            fwrite($out, $this->insert($quoted, $batch));
        }
        fwrite($out, "\n");
    }

    private function query(string $sql): \PDOStatement
    {
        return $this->pdo->query($sql) ?: throw new \RuntimeException('Query failed: ' . $sql);
    }

    /** @param list<string> $batch */
    private function insert(string $quoted, array $batch): string
    {
        return 'INSERT INTO ' . $quoted . " VALUES\n" . implode(",\n", $batch) . ";\n";
    }

    private function literal(mixed $value): string
    {
        return $value === null ? 'NULL' : $this->pdo->quote((string) $value);
    }

    private static function identifier(string $name): string
    {
        return '`' . str_replace('`', '``', $name) . '`';
    }
}
