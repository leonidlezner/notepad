<?php

declare(strict_types=1);

namespace Notebook\Tests;

use Notebook\Migrator;
use PDO;

final class MigratorTest extends DatabaseTestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/notebook-migrations-' . bin2hex(random_bytes(6));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        // Undo the fake schema so the real migrations stay the only state in the test DB.
        $this->pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        foreach (['fake_child', 'fake_parent'] as $table) {
            $this->pdo->exec("DROP TABLE IF EXISTS `$table`");
        }
        $this->pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
        $this->pdo->exec("DELETE FROM schema_migrations WHERE version LIKE '%\\_fake\\_%'");

        foreach (glob($this->dir . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->dir);
        parent::tearDown();
    }

    private function writeMigration(string $name, string $sql): void
    {
        file_put_contents($this->dir . '/' . $name . '.sql', $sql);
    }

    public function testRunAppliesPendingMigrationsAndReturnsTheirVersions(): void
    {
        $this->writeMigration('001_fake_parent', 'CREATE TABLE fake_parent (id INT PRIMARY KEY) ENGINE=InnoDB;');
        $this->writeMigration('002_fake_child', 'CREATE TABLE fake_child (id INT PRIMARY KEY, parent_id INT, FOREIGN KEY (parent_id) REFERENCES fake_parent(id)) ENGINE=InnoDB;');

        $applied = (new Migrator($this->pdo, $this->dir))->run();

        $this->assertSame(['001_fake_parent', '002_fake_child'], $applied);
        $tables = $this->pdo->query("SHOW TABLES LIKE 'fake\\_%'")->fetchAll(PDO::FETCH_COLUMN);
        $this->assertEqualsCanonicalizing(['fake_parent', 'fake_child'], $tables);
    }

    public function testMigrationsRunInFilenameOrder(): void
    {
        // 002 references a table created by 001. Running out of order would fail.
        $this->writeMigration('002_fake_child', 'CREATE TABLE fake_child (id INT PRIMARY KEY, parent_id INT, FOREIGN KEY (parent_id) REFERENCES fake_parent(id)) ENGINE=InnoDB;');
        $this->writeMigration('001_fake_parent', 'CREATE TABLE fake_parent (id INT PRIMARY KEY) ENGINE=InnoDB;');

        $applied = (new Migrator($this->pdo, $this->dir))->run();

        $this->assertSame(['001_fake_parent', '002_fake_child'], $applied);
    }

    public function testRunRecordsVersionsInSchemaMigrations(): void
    {
        $this->writeMigration('001_fake_parent', 'CREATE TABLE fake_parent (id INT PRIMARY KEY) ENGINE=InnoDB;');

        (new Migrator($this->pdo, $this->dir))->run();

        $versions = $this->pdo->query("SELECT version FROM schema_migrations WHERE version LIKE '%\\_fake\\_%'")
            ->fetchAll(PDO::FETCH_COLUMN);
        $this->assertSame(['001_fake_parent'], $versions);
    }

    public function testRunIsIdempotent(): void
    {
        $this->writeMigration('001_fake_parent', 'CREATE TABLE fake_parent (id INT PRIMARY KEY) ENGINE=InnoDB;');
        $migrator = new Migrator($this->pdo, $this->dir);

        $migrator->run();
        $second = $migrator->run();

        $this->assertSame([], $second);
    }

    public function testOnlyNewMigrationsAreAppliedOnLaterRuns(): void
    {
        $this->writeMigration('001_fake_parent', 'CREATE TABLE fake_parent (id INT PRIMARY KEY) ENGINE=InnoDB;');
        (new Migrator($this->pdo, $this->dir))->run();

        $this->writeMigration('002_fake_child', 'CREATE TABLE fake_child (id INT PRIMARY KEY) ENGINE=InnoDB;');
        $applied = (new Migrator($this->pdo, $this->dir))->run();

        $this->assertSame(['002_fake_child'], $applied);
    }

    public function testSchemaMigrationsTableHasExpectedColumns(): void
    {
        (new Migrator($this->pdo, $this->dir))->run();

        $columns = $this->pdo->query(
            "SELECT COLUMN_NAME, COLUMN_KEY FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'schema_migrations'"
        )->fetchAll(PDO::FETCH_KEY_PAIR);

        $this->assertArrayHasKey('version', $columns);
        $this->assertSame('PRI', $columns['version']);
        $this->assertArrayHasKey('applied_at', $columns);
    }

    public function testRealMigrationsDirectoryIsAlreadyAppliedAndIdempotent(): void
    {
        // DatabaseTestCase runs the real migrations/ once; a second run must be a no-op.
        $applied = (new Migrator($this->pdo, self::migrationsDir()))->run();

        $this->assertSame([], $applied);
        $count = (int) $this->pdo->query('SELECT COUNT(*) FROM schema_migrations')->fetchColumn();
        $this->assertGreaterThan(0, $count);
    }
}
