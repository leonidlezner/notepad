<?php

declare(strict_types=1);

namespace Notebook;

use PDO;

final class Database
{
    /**
     * @param array<string, string> $config
     */
    public static function connect(array $config): PDO
    {
        $dsn = sprintf(
            'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
            $config['db_host'],
            $config['db_port'],
            $config['db_name'],
        );
        return new PDO($dsn, $config['db_user'], $config['db_pass'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES utf8mb4, time_zone = '+00:00'",
        ]);
    }

    /** The database clock (UTC) as a DATETIME(6) string; one value stamps everything binned by one request. */
    public static function now(PDO $pdo): string
    {
        $statement = $pdo->query('SELECT NOW(6)');
        if ($statement === false) {
            throw new \RuntimeException('Could not read the database clock.');
        }
        return (string) $statement->fetchColumn();
    }

    /**
     * Runs the callback in a transaction: commits and returns its result, or rolls back and rethrows.
     * Transactions don't nest.
     *
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    public static function transaction(PDO $pdo, callable $callback): mixed
    {
        $alreadyOpen = $pdo->inTransaction();
        if ($alreadyOpen) {
            throw new \LogicException('A transaction is already open.');
        }
        $pdo->beginTransaction();
        try {
            $result = $callback();
            $pdo->commit();
            return $result;
        } catch (\Throwable $error) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $error;
        }
    }
}
