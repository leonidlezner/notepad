<?php

declare(strict_types=1);

// Router script for `php -S`: serve existing files (static/) directly, send everything else to index.php.
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
if ($path !== '/' && is_file(__DIR__ . $path)) {
    return false;
}
require __DIR__ . '/index.php';
