<?php

declare(strict_types=1);

// Router script for `php -S`: serve static files directly, send everything else to index.php.
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$file = $path === '/' ? false : realpath(__DIR__ . $path);
if ($file !== false && is_file($file)) {
    $static = realpath(__DIR__ . '/static');
    if ($static !== false && str_starts_with($file, $static . DIRECTORY_SEPARATOR)) {
        // ES module imports can't carry a version, so the browser must revalidate static files: no-cache plus an ETag.
        $types = ['js' => 'text/javascript', 'css' => 'text/css', 'html' => 'text/html', 'svg' => 'image/svg+xml', 'png' => 'image/png', 'ico' => 'image/x-icon', 'map' => 'application/json', 'woff2' => 'font/woff2'];
        $type = $types[strtolower(pathinfo($file, PATHINFO_EXTENSION))] ?? 'application/octet-stream';
        $etag = '"' . hash('xxh128', $file . filemtime($file) . filesize($file)) . '"';
        header('Cache-Control: no-cache');
        header('ETag: ' . $etag);
        header('X-Content-Type-Options: nosniff');
        if (($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $etag) {
            http_response_code(304);
            return true;
        }
        header('Content-Type: ' . $type . (in_array($type, ['text/javascript', 'text/css', 'text/html'], true) ? '; charset=utf-8' : ''));
        header('Content-Length: ' . filesize($file));
        readfile($file);
        return true;
    }
    return false;
}
require __DIR__ . '/index.php';
