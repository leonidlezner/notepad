<?php

declare(strict_types=1);

namespace Notebook\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Apache support: public/.htaccess must route every non-file request to index.php (like
 * public/router.php does for `php -S`), without blocking the app or setting PHP-FPM-unsafe directives.
 *
 * Static checks read the file. Behaviour checks use simulateRequest(), a small model of how Apache
 * resolves a path against the document root and the rewrite rule found in .htaccess.
 */
final class HtaccessTest extends TestCase
{
    private const DOCROOT = __DIR__ . '/../public';
    private const HTACCESS = self::DOCROOT . '/.htaccess';

    /** Directives that may appear inside <IfModule mod_php...> and nowhere else. */
    private const ALLOWED_PHP_INI = ['display_errors', 'log_errors'];

    public function testHtaccessExists(): void
    {
        $this->assertFileExists(self::HTACCESS, 'public/.htaccess is missing: Apache returns 404 for /accounts/login/');
    }

    public function testRewriteEngineIsEnabledInsideIfModule(): void
    {
        $content = $this->readHtaccess();
        $this->assertMatchesRegularExpression('/<IfModule\s+mod_rewrite\.c\s*>/i', $content);
        $block = $this->ifModuleBlock($content, 'mod_rewrite\.c');
        $this->assertNotNull($block, 'rewrite directives must be wrapped in <IfModule mod_rewrite.c>');
        $this->assertMatchesRegularExpression('/^\s*RewriteEngine\s+On\s*$/mi', $block);
    }

    public function testFallbackRuleComesAfterFileAndDirectoryConditions(): void
    {
        $lines = $this->directives($this->readHtaccess());

        $notFile = $this->indexOfDirective($lines, '/^RewriteCond\s+%\{REQUEST_FILENAME\}\s+!-f\s*$/i');
        $notDir = $this->indexOfDirective($lines, '/^RewriteCond\s+%\{REQUEST_FILENAME\}\s+!-d\s*$/i');
        $rule = $this->indexOfDirective($lines, '/^RewriteRule\s+\^\s+index\.php\s+\[L\]\s*$/i');

        $this->assertNotNull($notFile, 'missing: RewriteCond %{REQUEST_FILENAME} !-f');
        $this->assertNotNull($notDir, 'missing: RewriteCond %{REQUEST_FILENAME} !-d');
        $this->assertNotNull($rule, 'missing catch-all: RewriteRule ^ index.php [L]');
        $this->assertLessThan($rule, $notFile, '!-f condition must precede the rule');
        $this->assertLessThan($rule, $notDir, '!-d condition must precede the rule');
    }

    public function testDirectoryListingsAreDisabled(): void
    {
        $this->assertMatchesRegularExpression(
            '/^\s*Options\s+-Indexes\s*$/mi',
            $this->readHtaccess(),
            'directory listings must be disabled with Options -Indexes',
        );
    }

    public function testPhpDirectivesOnlyInsideAllowedIfModule(): void
    {
        $content = $this->readHtaccess();
        $outside = preg_replace('/<IfModule\s+mod_php[^>]*>.*?<\/IfModule>/is', '', $content) ?? '';

        $this->assertDoesNotMatchRegularExpression(
            '/^\s*php[_-](value|flag|admin_value|admin_flag)\b/mi',
            $outside,
            'php_value/php_flag outside <IfModule mod_php...> crash Apache under PHP-FPM',
        );

        preg_match_all('/<IfModule\s+(mod_php[^>]*)>(.*?)<\/IfModule>/is', $content, $blocks, PREG_SET_ORDER);
        foreach ($blocks as $block) {
            preg_match_all('/^\s*php[_-](?:value|flag|admin_value|admin_flag)\s+(\S+)/mi', $block[2], $settings);
            foreach ($settings[1] as $name) {
                $this->assertContains(
                    strtolower($name),
                    self::ALLOWED_PHP_INI,
                    "setting '$name' is not allowed in <IfModule {$block[1]}>",
                );
            }
        }
    }

    public function testNoAccessBlockingDirectives(): void
    {
        $content = $this->readHtaccess();
        $this->assertDoesNotMatchRegularExpression('/^\s*AuthType\b/mi', $content);
        $this->assertDoesNotMatchRegularExpression('/^\s*Require\s+all\s+denied\b/mi', $content);
    }

    public function testRootRequestResolvesToIndexPhp(): void
    {
        $this->assertFileExists(self::DOCROOT . '/index.php');
        $this->assertSame('index.php', $this->simulateRequest('/'));
    }

    public function testExtensionlessAppRouteIsRewrittenToIndexPhp(): void
    {
        $this->assertSame('index.php', $this->simulateRequest('/accounts/login/'));
    }

    public function testApiRouteIsRewrittenToIndexPhp(): void
    {
        $this->assertSame('index.php', $this->simulateRequest('/api/tree/'));
    }

    public function testExistingStaticFileIsServedDirectly(): void
    {
        $this->assertFileExists(self::DOCROOT . '/static/notes/js/main.js');
        $this->assertSame('/static/notes/js/main.js', $this->simulateRequest('/static/notes/js/main.js'));
    }

    /**
     * Model of Apache's per-request decision for a document root:
     *  - an existing file is served as is (returns its URL path);
     *  - an existing directory serves its DirectoryIndex (index.php) if present;
     *  - anything else goes through the .htaccess catch-all (`RewriteRule ^ index.php [L]` with the
     *    !-f and !-d conditions), which returns 'index.php';
     *  - without that rule Apache answers 404 (returns '404').
     */
    private function simulateRequest(string $urlPath): string
    {
        $path = (string) parse_url($urlPath, PHP_URL_PATH);
        $fs = self::DOCROOT . $path;

        if (is_file($fs)) {
            return $path;
        }
        if (is_dir($fs) && is_file(rtrim($fs, '/') . '/index.php')) {
            return 'index.php';
        }
        if ($this->hasCatchAllRewrite()) {
            return 'index.php';
        }

        return '404';
    }

    private function hasCatchAllRewrite(): bool
    {
        if (!is_file(self::HTACCESS)) {
            return false;
        }
        $lines = $this->directives($this->readHtaccess());

        return $this->indexOfDirective($lines, '/^RewriteEngine\s+On\s*$/i') !== null
            && $this->indexOfDirective($lines, '/^RewriteCond\s+%\{REQUEST_FILENAME\}\s+!-f\s*$/i') !== null
            && $this->indexOfDirective($lines, '/^RewriteCond\s+%\{REQUEST_FILENAME\}\s+!-d\s*$/i') !== null
            && $this->indexOfDirective($lines, '/^RewriteRule\s+\^\s+index\.php\s+\[L\]\s*$/i') !== null;
    }

    private function readHtaccess(): string
    {
        $this->assertFileExists(self::HTACCESS, 'public/.htaccess is missing');

        return (string) file_get_contents(self::HTACCESS);
    }

    /** Non-comment, trimmed, non-empty lines. */
    private function directives(string $content): array
    {
        $lines = [];
        foreach (preg_split('/\R/', $content) ?: [] as $line) {
            $line = trim($line);
            if ($line !== '' && !str_starts_with($line, '#')) {
                $lines[] = $line;
            }
        }

        return $lines;
    }

    private function indexOfDirective(array $lines, string $pattern): ?int
    {
        foreach ($lines as $i => $line) {
            if (preg_match($pattern, $line) === 1) {
                return $i;
            }
        }

        return null;
    }

    private function ifModuleBlock(string $content, string $module): ?string
    {
        if (preg_match("/<IfModule\\s+$module\\s*>(.*?)<\\/IfModule>/is", $content, $m) !== 1) {
            return null;
        }

        return $m[1];
    }
}
