<?php

declare(strict_types=1);

namespace Notebook\Tests;

use PDO;

/**
 * Checks the real migrations/ schema and its foreign key cascades.
 */
final class SchemaTest extends DatabaseTestCase
{
    private const TABLES = ['users', 'folders', 'notes', 'login_attempts'];

    /** @return array<string, mixed>|false */
    private function column(string $table, string $column): array|false
    {
        $stmt = $this->pdo->prepare(
            'SELECT DATA_TYPE, IS_NULLABLE, COLUMN_DEFAULT, EXTRA, COLUMN_KEY,
                    CHARACTER_MAXIMUM_LENGTH, DATETIME_PRECISION
             FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?'
        );
        $stmt->execute([$table, $column]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    private function insertUser(string $username): int
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO users (username, password_hash, created_at) VALUES (?, ?, ?)'
        );
        $stmt->execute([$username, 'hash', '2026-01-01 00:00:00.000000']);
        return (int) $this->pdo->lastInsertId();
    }

    private function insertFolder(string $id, int $ownerId, ?string $parentId, string $name = 'Folder'): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO folders (id, owner_id, parent_id, name, created_at) VALUES (?, ?, ?, ?, ?)'
        );
        $stmt->execute([$id, $ownerId, $parentId, $name, '2026-01-01 00:00:00.000000']);
    }

    private function insertNote(string $id, int $ownerId, ?string $folderId, string $title = 'Note'): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO notes (id, owner_id, folder_id, title, body, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([$id, $ownerId, $folderId, $title, 'body', '2026-01-01 00:00:00.000000', '2026-01-01 00:00:00.000000']);
    }

    private function rowCount(string $table): int
    {
        return (int) $this->pdo->query("SELECT COUNT(*) FROM `$table`")->fetchColumn();
    }

    public function testAllExpectedTablesExistAsInnoDbWithUtf8mb4(): void
    {
        foreach (self::TABLES as $table) {
            $stmt = $this->pdo->prepare(
                'SELECT ENGINE, TABLE_COLLATION FROM information_schema.TABLES
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?'
            );
            $stmt->execute([$table]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            $this->assertNotFalse($row, "table $table should exist");
            $this->assertSame('InnoDB', $row['ENGINE'], "$table engine");
            $this->assertStringStartsWith('utf8mb4', $row['TABLE_COLLATION'], "$table collation");
        }
    }

    public function testUsersColumns(): void
    {
        $id = $this->column('users', 'id');
        $this->assertSame('bigint', $id['DATA_TYPE']);
        $this->assertStringContainsString('auto_increment', $id['EXTRA']);
        $this->assertSame('PRI', $id['COLUMN_KEY']);

        $this->assertNotFalse($this->column('users', 'password_hash'));

        $created = $this->column('users', 'created_at');
        $this->assertSame('datetime', $created['DATA_TYPE']);
        $this->assertSame(6, (int) $created['DATETIME_PRECISION']);
    }

    public function testUsernameIsUnique(): void
    {
        $stmt = $this->pdo->query(
            "SELECT NON_UNIQUE FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'username'"
        );
        $nonUnique = $stmt->fetchAll(PDO::FETCH_COLUMN);

        $this->assertContains(0, array_map('intval', $nonUnique), 'username needs a UNIQUE index');
    }

    public function testFoldersColumns(): void
    {
        $id = $this->column('folders', 'id');
        $this->assertSame('char', $id['DATA_TYPE']);
        $this->assertSame(36, (int) $id['CHARACTER_MAXIMUM_LENGTH']);
        $this->assertSame('PRI', $id['COLUMN_KEY']);

        $this->assertSame('YES', $this->column('folders', 'parent_id')['IS_NULLABLE']);
        $this->assertSame('NO', $this->column('folders', 'owner_id')['IS_NULLABLE']);
        $this->assertSame('NO', $this->column('folders', 'name')['IS_NULLABLE']);
        $this->assertSame(255, (int) $this->column('folders', 'name')['CHARACTER_MAXIMUM_LENGTH']);
        $this->assertSame(6, (int) $this->column('folders', 'created_at')['DATETIME_PRECISION']);
    }

    public function testNotesColumns(): void
    {
        $id = $this->column('notes', 'id');
        $this->assertSame('char', $id['DATA_TYPE']);
        $this->assertSame(36, (int) $id['CHARACTER_MAXIMUM_LENGTH']);
        $this->assertSame('PRI', $id['COLUMN_KEY']);

        $this->assertSame('YES', $this->column('notes', 'folder_id')['IS_NULLABLE']);

        $title = $this->column('notes', 'title');
        $this->assertSame(255, (int) $title['CHARACTER_MAXIMUM_LENGTH']);
        $this->assertStringContainsString('Untitled', (string) $title['COLUMN_DEFAULT']);

        $this->assertSame('longtext', $this->column('notes', 'body')['DATA_TYPE']);
        $this->assertSame(6, (int) $this->column('notes', 'created_at')['DATETIME_PRECISION']);
        $this->assertSame(6, (int) $this->column('notes', 'updated_at')['DATETIME_PRECISION']);
    }

    public function testLoginAttemptsColumns(): void
    {
        foreach (['id', 'username', 'ip', 'attempted_at'] as $column) {
            $this->assertNotFalse($this->column('login_attempts', $column), "login_attempts.$column");
        }

        $this->assertStringContainsString('auto_increment', $this->column('login_attempts', 'id')['EXTRA']);
        $this->assertSame(6, (int) $this->column('login_attempts', 'attempted_at')['DATETIME_PRECISION']);
    }

    public function testLoginAttemptsHasIndexesForPruningAndLookups(): void
    {
        $stmt = $this->pdo->prepare(
            'SELECT INDEX_NAME, COLUMN_NAME FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?
             ORDER BY INDEX_NAME, SEQ_IN_INDEX'
        );
        $stmt->execute(['login_attempts']);
        $indexes = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $indexes[$row['INDEX_NAME']][] = $row['COLUMN_NAME'];
        }

        $this->assertContains(['attempted_at'], array_values($indexes), 'login_attempts needs an index on (attempted_at)');
        $this->assertContains(['ip', 'attempted_at'], array_values($indexes), 'login_attempts needs an index on (ip, attempted_at)');
    }

    public function testDeletingFolderCascadesToSubfoldersAndNotes(): void
    {
        $owner = $this->insertUser('alice');
        $root = '11111111-1111-4111-8111-111111111111';
        $child = '22222222-2222-4222-8222-222222222222';
        $grandchild = '33333333-3333-4333-8333-333333333333';
        $this->insertFolder($root, $owner, null, 'root');
        $this->insertFolder($child, $owner, $root, 'child');
        $this->insertFolder($grandchild, $owner, $child, 'grandchild');
        $this->insertNote('44444444-4444-4444-8444-444444444444', $owner, $root);
        $this->insertNote('55555555-5555-4555-8555-555555555555', $owner, $grandchild);

        $this->pdo->prepare('DELETE FROM folders WHERE id = ?')->execute([$root]);

        $this->assertSame(0, $this->rowCount('folders'));
        $this->assertSame(0, $this->rowCount('notes'));
    }

    public function testDeletingParentFolderKeepsSiblingFolders(): void
    {
        $owner = $this->insertUser('alice');
        $parent = '11111111-1111-4111-8111-111111111111';
        $other = '66666666-6666-4666-8666-666666666666';
        $this->insertFolder($parent, $owner, null, 'parent');
        $this->insertFolder($other, $owner, null, 'other');

        $this->pdo->prepare('DELETE FROM folders WHERE id = ?')->execute([$parent]);

        $this->assertSame(1, $this->rowCount('folders'));
    }

    public function testDeletingUserCascadesToFoldersAndNotes(): void
    {
        $alice = $this->insertUser('alice');
        $bob = $this->insertUser('bob');
        $aliceFolder = '11111111-1111-4111-8111-111111111111';
        $bobFolder = '77777777-7777-4777-8777-777777777777';
        $this->insertFolder($aliceFolder, $alice, null);
        $this->insertFolder($bobFolder, $bob, null);
        $this->insertNote('44444444-4444-4444-8444-444444444444', $alice, $aliceFolder);
        $this->insertNote('88888888-8888-4888-8888-888888888888', $alice, null);
        $this->insertNote('99999999-9999-4999-8999-999999999999', $bob, $bobFolder);

        $this->pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$alice]);

        $this->assertSame(1, $this->rowCount('folders'));
        $this->assertSame(1, $this->rowCount('notes'));
        $this->assertSame(1, $this->rowCount('users'));
    }

    public function testDeletingFolderKeepsNoteWithFolderIdNull(): void
    {
        // folder_id is nullable; a note without a folder must not be touched by unrelated deletes.
        $owner = $this->insertUser('alice');
        $folder = '11111111-1111-4111-8111-111111111111';
        $this->insertFolder($folder, $owner, null);
        $this->insertNote('88888888-8888-4888-8888-888888888888', $owner, null);

        $this->pdo->prepare('DELETE FROM folders WHERE id = ?')->execute([$folder]);

        $this->assertSame(1, $this->rowCount('notes'));
    }

    public function testNoteWithUnknownFolderIsRejected(): void
    {
        $owner = $this->insertUser('alice');

        $this->expectException(\PDOException::class);
        $this->insertNote('44444444-4444-4444-8444-444444444444', $owner, '00000000-0000-4000-8000-000000000000');
    }
}
