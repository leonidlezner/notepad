<?php

declare(strict_types=1);

namespace Notebook\Tests;

use Notebook\View;
use PHPUnit\Framework\TestCase;

/** View::asset() appends the file's mtime as a cache-busting version query (asset cache busting). */
final class ViewAssetTest extends TestCase
{
    private const PUBLIC_DIR = __DIR__ . '/../public';

    public function testExistingAssetGetsMtimeVersion(): void
    {
        $path = '/static/notes/style.css';
        $mtime = filemtime(self::PUBLIC_DIR . $path);

        $this->assertSame($path . '?v=' . $mtime, View::asset($path));
    }

    public function testVendoredScriptGetsMtimeVersion(): void
    {
        $path = '/static/notes/vendor/marked.min.js';
        $mtime = filemtime(self::PUBLIC_DIR . $path);

        $this->assertSame($path . '?v=' . $mtime, View::asset($path));
    }

    public function testMissingAssetGetsPlainPath(): void
    {
        $this->assertSame('/static/notes/does-not-exist.css', View::asset('/static/notes/does-not-exist.css'));
    }
}
