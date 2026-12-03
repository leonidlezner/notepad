<?php

declare(strict_types=1);

ini_set('display_errors', '0');
ini_set('log_errors', '1');

require __DIR__ . '/../vendor/autoload.php';

use Notebook\App;
use Notebook\Config;
use Notebook\Database;
use Notebook\Request;
use Notebook\Response;
use Notebook\SecurityHeaders;

$request = Request::fromGlobals();
try {
    $config = Config::fromEnv(dirname(__DIR__) . '/.env');
    $response = (new App(Database::connect($config), $config))->handle($request);
} catch (Throwable $error) {
    // Startup failed (for example the database is down): say so without leaking details.
    error_log((string) $error);
    $response = str_starts_with($request->path(), '/api/')
        ? Response::json(['error' => 'internal error'], 500)
        : new Response(500, 'Internal error', ['Content-Type' => 'text/plain; charset=utf-8']);
    $response = SecurityHeaders::apply($response->withHeader('Cache-Control', 'no-store'), $request->isSecure());
}
$response->send();
