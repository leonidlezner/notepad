<?php

declare(strict_types=1);

namespace Notebook;

final class Config
{
    private const KEYS = [
        'APP_ENV' => 'app_env',
        'DB_HOST' => 'db_host',
        'DB_PORT' => 'db_port',
        'DB_NAME' => 'db_name',
        'DB_USER' => 'db_user',
        'DB_PASS' => 'db_pass',
    ];

    /** @return array<string, string> */
    public static function fromEnv(?string $envFile = null): array
    {
        $values = [];
        if ($envFile !== null && is_file($envFile)) {
            foreach (file($envFile, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
                $line = trim($line);
                if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) {
                    continue;
                }
                [$key, $value] = explode('=', $line, 2);
                $values[trim($key)] = trim($value);
            }
        }
        $config = [];
        foreach (self::KEYS as $envKey => $name) {
            $fromProcess = getenv($envKey);
            $config[$name] = $fromProcess !== false ? $fromProcess : ($values[$envKey] ?? '');
        }
        return $config;
    }
}
