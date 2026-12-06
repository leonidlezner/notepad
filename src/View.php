<?php

declare(strict_types=1);

namespace Notebook;

final class View
{
    /**
     * @param array<string, mixed> $vars
     */
    public static function render(string $template, array $vars = []): string
    {
        extract($vars, EXTR_SKIP);
        ob_start();
        require dirname(__DIR__) . '/templates/' . $template . '.php';
        return (string) ob_get_clean();
    }

    /** A public/ URL with the file's mtime as version, so browsers fetch a changed file; a missing file gets no version. */
    public static function asset(string $path): string
    {
        $mtime = @filemtime(dirname(__DIR__) . '/public' . $path);
        return $mtime === false ? $path : $path . '?v=' . $mtime;
    }

    public static function e(?string $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
