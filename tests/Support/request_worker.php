<?php

declare(strict_types=1);

/*
 * Runs one HTTP request in a fresh PHP process, so two requests can race on separate MySQL connections.
 * Usage: php request_worker.php <spec.json>
 * The spec file holds: config (DB settings), method, path, body, cookie (session cookie), csrf.
 * Prints {"status": int, "body": string} on STDOUT. Errors go to STDERR.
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
    $spec['method'],
    $spec['path'],
    ['Content-Type' => 'application/json', 'X-CSRF-Token' => $spec['csrf']],
    $spec['body'],
    [],
    ['session' => $spec['cookie']],
    ['REMOTE_ADDR' => '203.0.113.5'],
);
$response = $app->handle($request);

fwrite(STDOUT, (string) json_encode(['status' => $response->status(), 'body' => $response->body()]));
