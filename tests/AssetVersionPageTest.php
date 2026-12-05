<?php

declare(strict_types=1);

namespace Notebook\Tests;

/**
 * Pages reference every local static asset with a ?v=<mtime> query, so a changed file gets a new URL
 * (asset cache busting). No /static/ reference may be left without the version.
 */
final class AssetVersionPageTest extends ApiTestCase
{
    private const PUBLIC_DIR = __DIR__ . '/../public';

    private const APP_ASSETS = [
        '/static/notes/style.css',
        '/static/notes/vendor/marked.min.js',
        '/static/notes/vendor/purify.min.js',
        '/static/notes/vendor/codemirror.bundle.js',
        '/static/notes/js/main.js',
    ];

    private const LOGIN_ASSETS = [
        '/static/notes/style.css',
    ];

    /** @return list<string> every /static/ URL referenced by href or src in the HTML */
    private function staticRefs(string $html): array
    {
        preg_match_all('/\b(?:href|src)="(\/static\/[^"]*)"/', $html, $matches);
        return $matches[1];
    }

    /** @param list<string> $assets */
    private function assertVersioned(string $html, array $assets, string $page): void
    {
        foreach ($assets as $asset) {
            $expected = $asset . '?v=' . filemtime(self::PUBLIC_DIR . $asset);
            $this->assertContains($expected, $this->staticRefs($html), "$page must reference $expected");
        }
        foreach ($this->staticRefs($html) as $ref) {
            $this->assertMatchesRegularExpression('/\?v=\d+$/', $ref, "$page asset reference without a version: $ref");
        }
    }

    private function appPage(string $path): string
    {
        $response = $this->app->handle($this->buildRequest('GET', $path, [], '', ['session' => $this->cookieOf('alice')]));
        $this->assertSame(200, $response->status(), $response->body());
        return $response->body();
    }

    public function testRootPageVersionsAllAssets(): void
    {
        $this->assertVersioned($this->appPage('/'), self::APP_ASSETS, 'GET /');
    }

    public function testNoteUrlPageVersionsAllAssets(): void
    {
        $note = $this->insertNote('Mine', null, $this->aliceId, 'body');

        $this->assertVersioned($this->appPage("/notes/$note/"), self::APP_ASSETS, 'GET /notes/{uuid}/');
    }

    public function testLoginPageVersionsStylesheet(): void
    {
        $response = $this->app->handle($this->buildRequest('GET', '/accounts/login/'));

        $this->assertSame(200, $response->status(), $response->body());
        $this->assertVersioned($response->body(), self::LOGIN_ASSETS, 'GET /accounts/login/');
    }
}
