<?php

declare(strict_types=1);

namespace Notebook\Tests;

use Notebook\UserRepository;

/**
 * Covers the timing-equalisation of UserRepository::verify(): unknown usernames
 * must cost one password_verify() against a pre-computed DUMMY_HASH, so that a
 * fresh PHP process needs about the same time for known and unknown usernames.
 */
final class UserRepositoryDummyHashTest extends DatabaseTestCase
{
    private const TIMING_RUNS = 5;

    private function repo(): UserRepository
    {
        return new UserRepository($this->pdo);
    }

    private function preferredAlgo(): string|int
    {
        return defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT;
    }

    public function testDummyHashIsPublicConstantWithSameAlgorithmAndParamsAsRealHashes(): void
    {
        $dummy = UserRepository::DUMMY_HASH;
        $this->assertIsString($dummy);

        $this->repo()->create('alice', 'secret-pass');
        $real = (string) $this->pdo->query("SELECT password_hash FROM users WHERE username = 'alice'")->fetchColumn();

        $dummyInfo = password_get_info($dummy);
        $realInfo = password_get_info($real);
        $this->assertSame($this->preferredAlgo(), $dummyInfo['algo']);
        $this->assertSame($realInfo['algo'], $dummyInfo['algo']);
        $this->assertSame($realInfo['options'], $dummyInfo['options'], 'DUMMY_HASH must use the same cost parameters as real hashes');
        $this->assertFalse(password_needs_rehash($dummy, $this->preferredAlgo(), $realInfo['options']));
    }

    /** @return iterable<string, array{string}> */
    public static function ordinaryPasswordProvider(): iterable
    {
        yield 'dummy-password' => ['dummy-password'];
        yield 'empty string' => [''];
        yield 'username' => ['nobody'];
        yield 'common password' => ['password'];
        yield 'random text' => ['wrong-pass'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('ordinaryPasswordProvider')]
    public function testDummyHashNeverMatchesOrdinaryPassword(string $password): void
    {
        $this->assertFalse(password_verify($password, UserRepository::DUMMY_HASH));
    }

    public function testVerifyStillAcceptsCorrectPasswordForKnownUser(): void
    {
        $created = $this->repo()->create('alice', 'secret-pass');

        $user = $this->repo()->verify('alice', 'secret-pass');

        $this->assertNotNull($user);
        $this->assertSame($created['id'], $user['id']);
    }

    public function testVerifyReturnsNullForWrongPasswordAndForUnknownUser(): void
    {
        $this->repo()->create('alice', 'secret-pass');

        $this->assertNull($this->repo()->verify('alice', 'wrong-pass'));
        $this->assertNull($this->repo()->verify('nobody', 'wrong-pass'));
    }

    /**
     * TIMING TEST: depends on wall-clock time, so it can be flaky on a loaded machine.
     * Runs fresh PHP processes (interleaved known/unknown, 5 each) and compares medians.
     * Expected ratio about 1.0 after the fix (about 2.0 before). Skip with SKIP_TIMING_TESTS=1.
     */
    public function testUnknownUserVerifyTakesAboutSameTimeAsKnownUserInFreshProcess(): void
    {
        if (getenv('SKIP_TIMING_TESTS')) {
            $this->markTestSkipped('Timing test skipped because SKIP_TIMING_TESTS is set.');
        }
        $this->repo()->create('alice', 'secret-pass');

        $known = [];
        $unknown = [];
        for ($i = 0; $i < self::TIMING_RUNS; $i++) {
            $known[] = $this->probeMs('alice');
            $unknown[] = $this->probeMs('nobody');
        }

        $knownMedian = $this->median($known);
        $unknownMedian = $this->median($unknown);
        $ratio = $unknownMedian / $knownMedian;

        $this->assertLessThan(
            1.35,
            $ratio,
            sprintf(
                'TIMING (flaky by nature): unknown user takes %.1fx the time of a known user (median %.1f ms vs %.1f ms); usernames are enumerable.',
                $ratio,
                $unknownMedian,
                $knownMedian,
            ),
        );
        $this->assertGreaterThan(
            0.65,
            $ratio,
            sprintf(
                'TIMING (flaky by nature): unknown user is %.2fx the time of a known user (median %.1f ms vs %.1f ms); check the probe.',
                $ratio,
                $unknownMedian,
                $knownMedian,
            ),
        );
    }

    /** Runs verify('<username>', 'wrong') in a fresh PHP process and returns the time it took in ms. */
    private function probeMs(string $username): float
    {
        $config = $GLOBALS['NOTEBOOK_TEST_DB_CONFIG'];
        $env = [
            'APP_ENV' => 'test',
            'DB_HOST' => $config['db_host'],
            'DB_PORT' => $config['db_port'],
            'DB_NAME' => $config['db_name'],
            'DB_USER' => $config['db_user'],
            'DB_PASS' => $config['db_pass'],
        ];
        $probe = realpath(__DIR__ . '/Support/verify_probe.php');
        $process = proc_open(
            [PHP_BINARY, $probe, $username, 'wrong'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            $env,
        );
        $this->assertIsResource($process, 'could not start the probe process');
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);

        $this->assertSame(0, $exit, "probe process failed: $stderr");
        $this->assertMatchesRegularExpression('/^\d+\.\d{3} (null|user)$/', $stdout, 'unexpected probe output');
        return (float) explode(' ', $stdout)[0];
    }

    /** @param list<float> $values */
    private function median(array $values): float
    {
        sort($values);
        return $values[intdiv(count($values), 2)];
    }
}
