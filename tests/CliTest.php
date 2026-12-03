<?php

declare(strict_types=1);

namespace Notebook\Tests;

use Notebook\UserRepository;
use Notebook\Uuid;

final class CliTest extends AppTestCase
{
    private const ROOT = __DIR__ . '/..';

    /**
     * @param list<string> $args
     * @return array{exit: int, stdout: string, stderr: string}
     */
    private function runScript(string $script, array $args, string $stdin = ''): array
    {
        $config = $GLOBALS['NOTEBOOK_TEST_DB_CONFIG'];
        $env = [
            'PATH' => (string) getenv('PATH'),
            'APP_ENV' => 'test',
            'DB_HOST' => $config['db_host'],
            'DB_PORT' => $config['db_port'],
            'DB_NAME' => $config['db_name'],
            'DB_USER' => $config['db_user'],
            'DB_PASS' => $config['db_pass'],
        ];
        $command = array_merge([PHP_BINARY, self::ROOT . '/bin/' . $script], $args);
        $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, self::ROOT, $env);
        $this->assertIsResource($process);

        fwrite($pipes[0], $stdin);
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);

        return ['exit' => $exit, 'stdout' => (string) $stdout, 'stderr' => (string) $stderr];
    }

    private function userExists(string $username): bool
    {
        return (new UserRepository($this->pdo))->findByUsername($username) !== null;
    }

    public function testCreateUserWithPasswordStdin(): void
    {
        $result = $this->runScript('create-user.php', ['alice', '--password-stdin'], "correct-horse\n");

        $this->assertSame(0, $result['exit'], $result['stderr']);
        $this->assertStringContainsString('Created user alice', $result['stdout']);
        $user = (new UserRepository($this->pdo))->verify('alice', 'correct-horse');
        $this->assertNotNull($user);
    }

    public function testCreateUserReadsOnlyFirstStdinLineAsPassword(): void
    {
        $result = $this->runScript('create-user.php', ['alice', '--password-stdin'], "first-pass\nsecond-pass\n");

        $this->assertSame(0, $result['exit'], $result['stderr']);
        $this->assertNotNull((new UserRepository($this->pdo))->verify('alice', 'first-pass'));
    }

    public function testCreateUserWithoutFlagReadsPasswordFromPrompt(): void
    {
        // Assumption: when stdin is not a terminal the prompt reads the first line from stdin.
        $result = $this->runScript('create-user.php', ['alice'], "prompt-pass\n");

        $this->assertSame(0, $result['exit'], $result['stderr']);
        $this->assertNotNull((new UserRepository($this->pdo))->verify('alice', 'prompt-pass'));
    }

    public function testCreateUserDuplicateExitsWithOneAndMessage(): void
    {
        $this->createUser('alice', 'secret-pass');

        $result = $this->runScript('create-user.php', ['ALICE', '--password-stdin'], "other-pass\n");

        $this->assertSame(1, $result['exit']);
        $this->assertNotSame('', trim($result['stderr']));
    }

    public function testCreateUserEmptyPasswordExitsWithOne(): void
    {
        $result = $this->runScript('create-user.php', ['alice', '--password-stdin'], "\n");

        $this->assertSame(1, $result['exit']);
        $this->assertNotSame('', trim($result['stderr']));
        $this->assertFalse($this->userExists('alice'));
    }

    public function testCreateUserInvalidUsernameExitsWithOne(): void
    {
        $result = $this->runScript('create-user.php', ['   ', '--password-stdin'], "secret-pass\n");

        $this->assertSame(1, $result['exit']);
        $this->assertNotSame('', trim($result['stderr']));
    }

    public function testCreateUserWithControlCharacterNameExitsWithOneAndCreatesNothing(): void
    {
        $result = $this->runScript('create-user.php', ["al\x01ice", '--password-stdin'], "secret-pass\n");

        $this->assertSame(1, $result['exit']);
        $this->assertNotSame('', trim($result['stderr']));
        $count = (int) $this->pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
        $this->assertSame(0, $count);
    }

    public function testSetPasswordChangesPasswordAndDeletesSessions(): void
    {
        $app = $this->makeApp();
        $this->createUser('alice', 'old-pass');
        $cookie = $this->login($app, 'alice', 'old-pass');

        $result = $this->runScript('set-password.php', ['alice', '--password-stdin'], "new-pass\n");

        $this->assertSame(0, $result['exit'], $result['stderr']);
        $users = new UserRepository($this->pdo);
        $this->assertNull($users->verify('alice', 'old-pass'));
        $this->assertNotNull($users->verify('alice', 'new-pass'));
        $this->assertNull($this->sessionRow($cookie));
    }

    public function testSetPasswordUnknownUserExitsWithOne(): void
    {
        $result = $this->runScript('set-password.php', ['nobody', '--password-stdin'], "new-pass\n");

        $this->assertSame(1, $result['exit']);
        $this->assertNotSame('', trim($result['stderr']));
    }

    public function testDeleteUserWithYesFlagRemovesUserAndData(): void
    {
        $user = $this->createUser('alice', 'secret-pass');
        $this->pdo->prepare("INSERT INTO notes (id, owner_id, title, body) VALUES (?, ?, 'T', 'B')")
            ->execute(['11111111-1111-1111-1111-111111111111', $user['id']]);

        $result = $this->runScript('delete-user.php', ['alice', '--yes']);

        $this->assertSame(0, $result['exit'], $result['stderr']);
        $this->assertFalse($this->userExists('alice'));
        $count = (int) $this->pdo->query('SELECT COUNT(*) FROM notes')->fetchColumn();
        $this->assertSame(0, $count, 'notes of the deleted user must cascade');
    }

    public function testDeleteUserAsksForConfirmationAndAcceptsY(): void
    {
        $this->createUser('alice', 'secret-pass');

        $declined = $this->runScript('delete-user.php', ['alice'], "n\n");
        $this->assertTrue($this->userExists('alice'), 'answering n must keep the user');

        $confirmed = $this->runScript('delete-user.php', ['alice'], "y\n");
        $this->assertSame(0, $confirmed['exit'], $confirmed['stderr']);
        $this->assertFalse($this->userExists('alice'));
        $this->assertNotSame('', $declined['stdout'] . $declined['stderr'], 'should show a prompt');
    }

    public function testDeleteUnknownUserExitsWithOne(): void
    {
        $result = $this->runScript('delete-user.php', ['nobody', '--yes']);

        $this->assertSame(1, $result['exit']);
        $this->assertNotSame('', trim($result['stderr']));
    }

    public function testDeleteUserWithThirtyDeepChainExitsZeroAndRemovesData(): void
    {
        $user = $this->createUser('alice', 'secret-pass');
        $parent = null;
        for ($i = 0; $i < 30; $i++) {
            $id = Uuid::v4();
            $this->pdo->prepare('INSERT INTO folders (id, owner_id, parent_id, name) VALUES (?, ?, ?, ?)')
                ->execute([$id, $user['id'], $parent, "Level$i"]);
            $this->pdo->prepare('INSERT INTO notes (id, owner_id, folder_id, title, body) VALUES (?, ?, ?, ?, ?)')
                ->execute([Uuid::v4(), $user['id'], $id, "Note$i", '']);
            $parent = $id;
        }

        $result = $this->runScript('delete-user.php', ['alice', '--yes']);

        $this->assertSame(0, $result['exit'], $result['stderr']);
        $this->assertFalse($this->userExists('alice'));
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM folders')->fetchColumn());
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM notes')->fetchColumn());
    }
}
