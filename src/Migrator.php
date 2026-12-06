<?php

declare(strict_types=1);

namespace Notebook;

use PDO;

final class Migrator
{
    public function __construct(private PDO $pdo, private string $dir)
    {
    }

    /** @return list<string> the versions applied by this run */
    public function run(): array
    {
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS schema_migrations ('
            . 'version VARCHAR(255) NOT NULL PRIMARY KEY, applied_at DATETIME(6) NOT NULL'
            . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
        );
        $statement = $this->pdo->query('SELECT version FROM schema_migrations');
        if ($statement === false) {
            throw new \RuntimeException('Could not read the applied migrations.');
        }
        $done = $statement->fetchAll(PDO::FETCH_COLUMN);
        $files = glob(rtrim($this->dir, '/') . '/*.sql') ?: [];
        sort($files);
        $applied = [];
        foreach ($files as $file) {
            $version = basename($file, '.sql');
            if (in_array($version, $done, true)) {
                continue;
            }
            // MySQL DDL commits implicitly, so each file runs on its own without a transaction.
            $this->pdo->exec((string) file_get_contents($file));
            $this->pdo->prepare('INSERT INTO schema_migrations (version, applied_at) VALUES (?, UTC_TIMESTAMP(6))')
                ->execute([$version]);
            $applied[] = $version;
        }
        return $applied;
    }
}
