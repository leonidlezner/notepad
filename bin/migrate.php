<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use Notebook\Config;
use Notebook\Database;
use Notebook\Migrator;

$root = dirname(__DIR__);
$config = Config::fromEnv($root . '/.env');
if (in_array('--test', $argv, true)) {
    $config['db_name'] = getenv('DB_TEST_NAME') ?: 'notebook_test';
}
$applied = (new Migrator(Database::connect($config), $root . '/migrations'))->run();
echo $applied ? 'Applied: ' . implode(', ', $applied) . PHP_EOL : 'Nothing to migrate.' . PHP_EOL;
