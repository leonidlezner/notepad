<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use Notebook\Backup;
use Notebook\Config;
use Notebook\Database;

$root = dirname(__DIR__);
$path = null;
foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--help' || $arg === '-h') {
        echo "Usage: php bin/backup.php [file]\nWrites the whole database as SQL. Default: backups/notebook-<UTC time>.sql\nRestore with: mysql <db> < file.sql\n";
        exit(0);
    }
    $path = $arg;
}
$path ??= $root . '/backups/notebook-' . gmdate('Ymd-His') . '.sql';

$dir = dirname($path);
if (!is_dir($dir) && !mkdir($dir, 0700, true)) {
    fwrite(STDERR, "Cannot create $dir\n");
    exit(1);
}
$temp = $path . '.tmp';
$old = umask(0077);
$out = fopen($temp, 'wb');
umask($old);
if ($out === false) {
    fwrite(STDERR, "Cannot write $temp\n");
    exit(1);
}
try {
    (new Backup(Database::connect(Config::fromEnv($root . '/.env'))))->dump($out);
    fclose($out);
    rename($temp, $path);
} catch (Throwable $e) {
    fclose($out);
    unlink($temp);
    fwrite(STDERR, 'Backup failed: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
echo "Backup written to $path\n";
