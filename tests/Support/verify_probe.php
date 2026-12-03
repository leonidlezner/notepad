<?php

declare(strict_types=1);

/*
 * Timing probe for UserRepositoryDummyHashTest. Runs in a fresh PHP process so
 * that process-local caches (such as a static dummy hash) start empty.
 * Usage: php verify_probe.php <username> <password>
 * Prints the wall time of the verify() call in milliseconds on STDOUT.
 */

require __DIR__ . '/../../vendor/autoload.php';

use Notebook\Config;
use Notebook\Database;
use Notebook\UserRepository;

[, $username, $password] = $argv;

$repo = new UserRepository(Database::connect(Config::fromEnv()));

$start = hrtime(true);
$user = $repo->verify($username, $password);
$elapsedMs = (hrtime(true) - $start) / 1e6;

fwrite(STDOUT, sprintf('%.3f %s', $elapsedMs, $user === null ? 'null' : 'user'));
