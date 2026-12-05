<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

/**
 * Reads the .env file at the project root without depending on Notebook\Config,
 * so the test bootstrap works even before the application code exists.
 * The test database name (DB_TEST_NAME) replaces DB_NAME.
 */
$envFile = __DIR__ . '/../.env';
$env = [];
if (is_file($envFile)) {
    foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
            continue;
        }
        [$key, $value] = explode('=', $line, 2);
        $env[trim($key)] = trim($value);
    }
}

$GLOBALS['NOTEBOOK_TEST_DB_CONFIG'] = [
    'app_env' => 'test',
    'db_host' => $env['DB_HOST'] ?? '127.0.0.1',
    'db_port' => $env['DB_PORT'] ?? '3307',
    'db_name' => getenv('DB_TEST_NAME') ?: ($env['DB_TEST_NAME'] ?? 'notebook_test'),
    'db_user' => $env['DB_USER'] ?? 'notebook',
    'db_pass' => $env['DB_PASS'] ?? 'notebook',
];
