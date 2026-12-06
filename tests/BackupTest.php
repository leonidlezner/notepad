<?php

declare(strict_types=1);

namespace Notebook\Tests;

use Notebook\Backup;
use PDO;

final class BackupTest extends AppTestCase
{
    private function dump(): string
    {
        $out = fopen('php://memory', 'w+b');
        $this->assertNotFalse($out);
        (new Backup($this->pdo))->dump($out);
        rewind($out);
        return (string) stream_get_contents($out);
    }

    public function testDumpContainsStructureAndRows(): void
    {
        $this->createUser('alice-backup', 'secret-pass');

        $sql = $this->dump();

        $this->assertStringContainsString('CREATE TABLE `users`', $sql);
        $this->assertStringContainsString('CREATE TABLE `sessions`', $sql);
        $this->assertStringContainsString("'alice-backup'", $sql);
    }

    public function testDumpRestoresDataIncludingAwkwardValues(): void
    {
        $user = $this->createUser('bob-backup', 'secret-pass');
        $title = "Quote ' \" back\\slash\nnewline ünï 😀";
        $body = "line1\r\nline2 NULL ;-- x";
        $this->pdo->prepare('INSERT INTO notes (id, owner_id, title, body) VALUES (UUID(), ?, ?, ?)')
            ->execute([$user['id'], $title, $body]);
        $sql = $this->dump();

        $this->pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        $this->pdo->exec('DELETE FROM notes');
        $this->pdo->exec('DELETE FROM users');
        $this->pdo->exec('SET FOREIGN_KEY_CHECKS = 1');

        $config = $GLOBALS['NOTEBOOK_TEST_DB_CONFIG'];
        $restore = new PDO(
            sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $config['db_host'], $config['db_port'], $config['db_name']),
            $config['db_user'],
            $config['db_pass'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => true]
        );
        $restore->exec($sql);

        $stmt = $this->pdo->query('SELECT title, body FROM notes');
        $this->assertNotFalse($stmt);
        $row = $stmt->fetch();
        $this->assertSame($title, $row['title']);
        $this->assertSame($body, $row['body']);
        $users = $this->pdo->query("SELECT COUNT(*) FROM users WHERE username = 'bob-backup'");
        $this->assertNotFalse($users);
        $this->assertSame(1, (int) $users->fetchColumn());
    }
}
