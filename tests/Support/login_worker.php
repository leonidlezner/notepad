<?php

declare(strict_types=1);

/*
 * Sends one wrong-password login POST in a fresh PHP process, so several logins can race on separate MySQL connections.
 * Usage: php login_worker.php <spec.json>
 * The spec file holds: config (DB settings), username, cookie (session cookie), csrf.
 * Prints {"status": int} on STDOUT. Errors go to STDERR.
 */

require __DIR__ . '/../../vendor/autoload.php';

use Notebook\App;
use Notebook\Database;
use Notebook\Request;

[, $specFile] = $argv;
$spec = json_decode((string) file_get_contents($specFile), true, 512, JSON_THROW_ON_ERROR);

$config = $spec['config'];
$app = new App(Database::connect($config), $config);
$request = new Request(
    'POST',
    '/accounts/login/',
    ['Content-Type' => 'application/x-www-form-urlencoded'],
    http_build_query(['username' => $spec['username'], 'password' => 'wrong-pass', 'csrf_token' => $spec['csrf']]),
    [],
    ['session' => $spec['cookie']],
    ['REMOTE_ADDR' => '203.0.113.5'],
);
$response = $app->handle($request);

fwrite(STDOUT, (string) json_encode(['status' => $response->status()]));
