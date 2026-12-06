<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use Notebook\Config;
use Notebook\Database;
use Notebook\UserRepository;

function cli_users(): UserRepository
{
    return new UserRepository(Database::connect(Config::fromEnv(dirname(__DIR__) . '/.env')));
}

function cli_fail(string $message): never
{
    fwrite(STDERR, $message . PHP_EOL);
    exit(1);
}

/**
 * @param list<string> $argv
 */
function cli_password(array $argv, string $prompt = 'Password: '): string
{
    if (in_array('--password-stdin', $argv, true) || !stream_isatty(STDIN)) {
        return rtrim((string) fgets(STDIN), "\r\n");
    }
    fwrite(STDERR, $prompt);
    shell_exec('stty -echo');
    $password = rtrim((string) fgets(STDIN), "\r\n");
    shell_exec('stty echo');
    fwrite(STDERR, PHP_EOL);
    return $password;
}

/**
 * @param list<string> $argv
 */
function cli_username(array $argv): string
{
    $args = array_values(array_filter(array_slice($argv, 1), fn (string $a): bool => !str_starts_with($a, '--')));
    return $args[0] ?? cli_fail('Usage: php ' . basename($argv[0]) . ' <username> [options]');
}
