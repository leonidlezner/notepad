<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use Notebook\App;
use Notebook\Config;
use Notebook\Database;
use Notebook\Request;

$config = Config::fromEnv(dirname(__DIR__) . '/.env');
$app = new App(Database::connect($config), $config);
$app->handle(Request::fromGlobals())->send();
