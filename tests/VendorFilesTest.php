<?php

declare(strict_types=1);

namespace Notebook\Tests;

use PHPUnit\Framework\TestCase;

/**
 * The vendored marked and DOMPurify builds in public/static/notes/vendor/ must match the versions
 * pinned in tools/vendor/ (package.json exact pins, package-lock.json resolved entries with sha512
 * integrity from the npm registry), and must be usable browser builds.
 */
final class VendorFilesTest extends TestCase
{
    private const VENDOR = __DIR__ . '/../public/static/notes/vendor';
    private const TOOLS = __DIR__ . '/../tools/vendor';
    private const MARKED = self::VENDOR . '/marked.min.js';
    private const PURIFY = self::VENDOR . '/purify.min.js';
    private const MAX_BYTES = 120 * 1024;

    /** @return array<string, mixed> */
    private function lockPackages(): array
    {
        $lock = json_decode((string) file_get_contents(self::TOOLS . '/package-lock.json'), true, 512, JSON_THROW_ON_ERROR);
        return $lock['packages'];
    }

    /** @return array<string, mixed> */
    private function packageJson(): array
    {
        return json_decode((string) file_get_contents(self::TOOLS . '/package.json'), true, 512, JSON_THROW_ON_ERROR);
    }

    private function headerVersion(string $file, string $pattern): ?string
    {
        $head = substr((string) file_get_contents($file), 0, 400);
        return preg_match($pattern, $head, $m) ? $m[1] : null;
    }

    public function testMarkedHeaderVersionMatchesLockFile(): void
    {
        $locked = $this->lockPackages()['node_modules/marked']['version'];
        $this->assertSame($locked, $this->headerVersion(self::MARKED, '/marked v(\d+\.\d+\.\d+)/'));
    }

    public function testDompurifyHeaderVersionMatchesLockFile(): void
    {
        $locked = $this->lockPackages()['node_modules/dompurify']['version'];
        $this->assertSame($locked, $this->headerVersion(self::PURIFY, '/DOMPurify (\d+\.\d+\.\d+)/'));
    }

    public function testPackageJsonPinsAreExactAndMatchLockFile(): void
    {
        $deps = $this->packageJson()['dependencies'];
        $packages = $this->lockPackages();
        foreach (['marked', 'dompurify'] as $name) {
            $this->assertArrayHasKey($name, $deps);
            $this->assertMatchesRegularExpression('/^\d+\.\d+\.\d+$/', $deps[$name], "$name must be an exact pin");
            $this->assertSame($packages["node_modules/$name"]['version'], $deps[$name], "$name pin != lock file");
        }
    }

    public function testLockFileEntriesHaveSha512IntegrityAndRegistryUrl(): void
    {
        $packages = $this->lockPackages();
        foreach (['marked', 'dompurify'] as $name) {
            $entry = $packages["node_modules/$name"];
            $this->assertMatchesRegularExpression('/^sha512-[A-Za-z0-9+\/]+=*$/', $entry['integrity'] ?? '', "$name integrity");
            $this->assertStringStartsWith(
                "https://registry.npmjs.org/$name/-/$name-{$entry['version']}.tgz",
                $entry['resolved'] ?? '',
                "$name resolved",
            );
        }
    }

    public function testVendoredFilesAreNonEmptyMinifiedBuilds(): void
    {
        foreach ([self::MARKED, self::PURIFY] as $file) {
            $this->assertFileExists($file);
            $size = filesize($file);
            $this->assertGreaterThan(1000, $size, basename($file) . ' is empty');
            $this->assertLessThan(self::MAX_BYTES, $size, basename($file) . ' is not minified or too big');
            $content = (string) file_get_contents($file);
            if (preg_match('~sourceMappingURL=(\S+)~', $content, $m)) {
                $this->assertFileExists(self::VENDOR . '/' . trim($m[1]), 'source map referenced but missing');
            }
        }
    }

    public function testMarkedUmdWrapperExposesGlobal(): void
    {
        $content = (string) file_get_contents(self::MARKED);
        $this->assertStringContainsString('typeof exports', $content);
        $this->assertStringContainsString('marked', $content);
    }

    public function testDompurifyBuildExposesGlobal(): void
    {
        $content = (string) file_get_contents(self::PURIFY);
        $this->assertStringContainsString('DOMPurify', $content);
    }

    public function testBrowserGlobalsWorkInVmContext(): void
    {
        exec('command -v node 2>/dev/null', $out, $code);
        if ($code !== 0) {
            $this->markTestSkipped('node is not available');
        }
        $script = <<<'JS'
        const vm = require('vm'), fs = require('fs');
        const ctx = { console };
        ctx.window = ctx; ctx.self = ctx;
        vm.createContext(ctx);
        vm.runInContext(fs.readFileSync(process.argv[1], 'utf8'), ctx);
        const out = { marked: typeof ctx.marked, html: ctx.marked && ctx.marked.parse('# x') };
        try { vm.runInContext(fs.readFileSync(process.argv[2], 'utf8'), ctx); } catch (e) { out.purifyError = String(e); }
        out.DOMPurify = typeof ctx.DOMPurify;
        out.purifyVersion = ctx.DOMPurify && ctx.DOMPurify.version;
        console.log(JSON.stringify(out));
        JS;
        $command = 'node -e ' . escapeshellarg($script) . ' ' . escapeshellarg(realpath(self::MARKED))
            . ' ' . escapeshellarg(realpath(self::PURIFY)) . ' 2>&1';
        exec($command, $output, $exitCode);
        $this->assertSame(0, $exitCode, implode("\n", $output));
        $result = json_decode(implode("\n", $output), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('object', $result['marked']);
        $this->assertSame("<h1>x</h1>\n", $result['html']);
        $this->assertContains($result['DOMPurify'], ['object', 'function']);
        $this->assertSame($this->lockPackages()['node_modules/dompurify']['version'], $result['purifyVersion'] ?? null);
    }
}
