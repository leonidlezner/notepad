<?php

declare(strict_types=1);

namespace Notebook\Tests\Ui;

/**
 * The Excalidraw library panel and its server-backed library (docs/adr/0013-excalidraw-bundle.md): the Browse link
 * returns into the app tab, a library link opened with #addLibrary=... is confirmed and stored per user, and library
 * edits persist. The library host is reached only through a stubbed window.fetch (see stubScript()).
 */
final class ExcalidrawLibraryUiTest extends ExcalidrawUiTestCase
{
    private const PACK_URL = 'https://libraries.excalidraw.com/libraries/test/pack.excalidrawlib';
    private const EVIL_URL = 'https://evil.example/x.excalidrawlib';

    /** A library file with one item holding the fixture rectangle, as libraries.excalidraw.com serves it. */
    private function packBody(): string
    {
        $rect = json_decode(self::RECT_SCENE, true, 512, JSON_THROW_ON_ERROR)['elements'][0];
        return json_encode([
            'type' => 'excalidrawlib',
            'version' => 2,
            'source' => 'test',
            'libraryItems' => [['id' => 'item-1', 'status' => 'published', 'created' => 1, 'name' => 'Pack item', 'elements' => [$rect]]],
        ], JSON_THROW_ON_ERROR);
    }

    /**
     * Runs before the app loads: serves PACK_URL from memory, answers other libraries.excalidraw.com and evil.example
     * URLs with 404, and records every fetch URL in window.__fetchUrls and every CSP violation in window.__cspViolations.
     */
    private function stubScript(): string
    {
        $pack = json_encode(self::PACK_URL, JSON_THROW_ON_ERROR);
        $body = json_encode($this->packBody(), JSON_THROW_ON_ERROR);
        return <<<JS
        (() => {
          const PACK = {$pack};
          const BODY = {$body};
          window.__fetchUrls = [];
          window.__cspViolations = [];
          document.addEventListener('securitypolicyviolation', (e) => window.__cspViolations.push(e.violatedDirective + ' ' + e.blockedURI));
          const realFetch = window.fetch.bind(window);
          window.fetch = (input, init) => {
            const url = typeof input === 'string' ? input : (input instanceof URL ? input.href : input.url);
            window.__fetchUrls.push(url);
            if (url === PACK) {
              return Promise.resolve(new Response(BODY, { status: 200, headers: { 'Content-Type': 'application/json' } }));
            }
            if (url.startsWith('https://libraries.excalidraw.com/') || url.startsWith('https://evil.example/')) {
              return Promise.resolve(new Response('', { status: 404 }));
            }
            return realFetch(input, init);
          };
        })();
        JS;
    }

    private function deepLink(string $drawing, string $library): string
    {
        return self::$baseUrl . "/notes/$drawing/#addLibrary=" . rawurlencode($library) . '&token=abc';
    }

    /** Saves the library through PUT /api/library/ from the open app page, with the page's own CSRF token. */
    private function putLibraryFromPage(array $items): void
    {
        $status = $this->page->evaluate(
            '(items) => fetch("/api/library/", { method: "PUT", credentials: "same-origin", headers: { "Content-Type": "application/json", "X-CSRF-Token": document.querySelector("#logout-form [name=csrf_token]").value }, body: JSON.stringify({ libraryItems: items }) }).then((r) => r.status)',
            $items,
        );
        $this->assertSame(200, $status, 'PUT /api/library/ must store the library');
    }

    /** @return list<array<string, mixed>> the library the server returns for alice (GET /api/library/, called from the open app page). */
    private function storedLibraryItems(): array
    {
        return (array) $this->page->evaluate(
            '() => fetch("/api/library/", { credentials: "same-origin" }).then((r) => r.json()).then((j) => j.libraryItems)'
        );
    }

    private function waitForStoredItems(int $count, int $ms = 10000): void
    {
        $deadline = microtime(true) + $ms / 1000;
        while (count($this->storedLibraryItems()) !== $count) {
            if (microtime(true) >= $deadline) {
                $this->fail("server library never reached $count item(s) within $ms ms");
            }
            usleep(100_000);
        }
    }

    /** While a shape is selected the panel shows one more cell, for adding the selection to the library. */
    private function deselect(): void
    {
        $this->page->locator(self::CANVAS)->click(['position' => ['x' => 700, 'y' => 450]]);
    }

    private function confirmCount(): int
    {
        return count(array_filter($this->dialogs, static fn (array $d): bool => $d[0] === 'confirm'));
    }

    private function openLibrary(): void
    {
        if (!$this->visible('.layer-ui__library')) {
            $this->page->click('.default-sidebar-trigger');
        }
        $this->page->waitForSelector('.layer-ui__library');
    }

    private function libraryUnits(): int
    {
        return $this->elementCount('.layer-ui__library .library-unit');
    }

    /** Polls the open library panel until it lists $count units; the failure says what the panel looks like. */
    private function waitForLibraryUnits(int $count, int $ms = 10000): void
    {
        $deadline = microtime(true) + $ms / 1000;
        while ($this->libraryUnits() !== $count) {
            if (microtime(true) >= $deadline) {
                $this->fail(sprintf(
                    'panel lists %d unit(s), expected %d; panel visible=%s, sidebar visible=%s',
                    $this->libraryUnits(),
                    $count,
                    json_encode($this->visible('.layer-ui__library')),
                    json_encode($this->visible('.default-sidebar')),
                ));
            }
            usleep(100_000);
        }
    }

    private function fetchedUrls(): array
    {
        return (array) $this->page->evaluate('() => window.__fetchUrls || []');
    }

    private function libraryHostRequests(): array
    {
        $resources = (array) $this->page->evaluate(
            '() => performance.getEntriesByType("resource").map((e) => e.name).filter((n) => n.includes("libraries.excalidraw.com"))'
        );
        return array_merge($resources, array_filter($this->fetchedUrls(), static fn (string $u): bool => str_contains($u, 'libraries.excalidraw.com')));
    }

    private const RETURN_PATH = '/static/notes/library-return.html';

    /** Opens the library panel of the open drawing and returns the Browse link's href. */
    private function browseHref(): string
    {
        $this->openLibrary();
        return (string) $this->page->locator('a.library-menu-browse-button')->getAttribute('href');
    }

    private function tokenOf(string $href): string
    {
        parse_str((string) parse_url($href, PHP_URL_QUERY), $query);
        return (string) ($query['token'] ?? '');
    }

    /** Opens the return page in a new tab of the same context, the way the library site opens it after "Add". */
    private function returnTab(string $hash): UiPage
    {
        $tab = new UiPage($this->context->newPage());
        $tab->page->setDefaultTimeout(10000);
        $tab->goto(self::$baseUrl . self::RETURN_PATH . $hash);
        return $tab;
    }

    private function statusOf(UiPage $tab): string
    {
        try {
            return (string) $tab->evaluate('() => document.querySelector("#status")?.textContent ?? ""');
        } catch (\Throwable) {
            return '';
        }
    }

    private function addLibraryHash(string $token): string
    {
        return '#addLibrary=' . rawurlencode(self::PACK_URL) . '&token=' . $token;
    }

    /** Waits until the tab is closed or shows $text; returns whether it was closed. */
    private function waitForClosedOrText(UiPage $tab, string $text, int $ms): bool
    {
        $deadline = microtime(true) + $ms / 1000;
        while (true) {
            if ($tab->page->isClosed()) {
                return true;
            }
            if (str_contains($this->statusOf($tab), $text)) {
                return false;
            }
            if (microtime(true) >= $deadline) {
                $this->fail("tab neither closed nor showed '$text' within $ms ms; status=" . json_encode($this->statusOf($tab)));
            }
            usleep(100_000);
        }
    }

    private function waitForStatusText(UiPage $tab, string $text, int $ms): void
    {
        $deadline = microtime(true) + $ms / 1000;
        while (!str_contains($this->statusOf($tab), $text)) {
            if (microtime(true) >= $deadline) {
                $this->fail("tab did not show '$text' within $ms ms; status=" . json_encode($this->statusOf($tab)));
            }
            usleep(100_000);
        }
    }

    public function testOpeningDrawingLeavesWindowNameEmpty(): void
    {
        Note::create(owner: $this->user, title: 'Board', body: self::RECT_SCENE, type: 'excalidraw');
        $this->openApp();

        $this->openDrawing('Board');

        $this->assertSame('', $this->page->evaluate('() => window.name'));
    }

    public function testBrowseLinkReturnsIntoTheLibraryReturnPage(): void
    {
        Note::create(owner: $this->user, title: 'Board', body: self::RECT_SCENE, type: 'excalidraw');
        $this->openApp();
        $this->openDrawing('Board');

        $href = $this->browseHref();
        $link = $this->page->locator('a.library-menu-browse-button');

        $this->assertStringStartsWith('https://libraries.excalidraw.com', $href);
        $this->assertStringContainsString('target=_blank', $href);
        $this->assertStringContainsString('useHash=true', $href);
        $this->assertStringContainsString('referrer=' . self::$baseUrl . self::RETURN_PATH . '&', $href);
        $this->assertNotSame('', $this->tokenOf($href), $href);
        $this->assertStringContainsString('token=', $href);
        $this->assertSame('_excalidraw_libraries', $link->getAttribute('target'));
    }

    /**
     * The main hand-over: tab A keeps a dirty, unsaved drawing; tab B (the return page) sends the library to it. Tab A
     * must take the library, store it and show it, without reloading and without asking again: the token matches that tab, so
     * Excalidraw adds it directly (the user already chose "Add" on the library site).
     */
    public function testHandOverAddsLibraryToTheOpenDrawingWithoutReload(): void
    {
        $this->context->addInitScript($this->stubScript());
        Note::create(owner: $this->user, title: 'Board', body: '', type: 'excalidraw');
        $this->openApp();
        $this->openDrawing('Board');
        $this->drawRectangle();
        $this->deselect();
        $this->page->evaluate('() => { window.__marker = 1; }');
        $token = $this->tokenOf($this->browseHref());

        $tab = $this->returnTab($this->addLibraryHash($token));

        $this->waitForStoredItems(1);
        $this->assertSame(0, $this->confirmCount(), 'the token matches, so there is no second confirmation');
        $this->assertSame(1, $this->page->evaluate('() => window.__marker'), 'tab A did not reload');
        $this->assertTrue($this->saveEnabled(), 'the drawing is still unsaved');
        $items = $this->storedLibraryItems();
        $this->assertCount(1, $items);
        $this->assertSame('item-1', $items[0]['id']);
        $this->waitForLibraryUnits(1);
        $this->waitForClosedOrText($tab, 'You can close this tab', 4000);
        $this->assertSame([], $this->page->pageErrors());
    }

    public function testWrongTokenStoresNothingAndTheReturnPageSaysSo(): void
    {
        $this->context->addInitScript($this->stubScript());
        Note::create(owner: $this->user, title: 'Board', body: '', type: 'excalidraw');
        $this->openApp();
        $this->openDrawing('Board');

        $tab = $this->returnTab($this->addLibraryHash('no-such-tab'));

        $this->waitForStatusText($tab, 'Could not find the drawing tab', 5000);
        $this->assertFalse($tab->page->isClosed(), 'the return page stays open');
        $this->assertSame(0, $this->confirmCount(), 'no confirm in the drawing tab');
        $this->assertSame([], $this->storedLibraryItems());
    }

    public function testOnlyTheDrawingTabWithTheTokenPrompts(): void
    {
        $this->context->addInitScript($this->stubScript());
        Note::create(owner: $this->user, title: 'First', body: '', type: 'excalidraw');
        Note::create(owner: $this->user, title: 'Second', body: '', type: 'excalidraw');
        $this->openApp();
        $this->openDrawing('First');
        $this->drawRectangle();
        $this->deselect();
        $token = $this->tokenOf($this->browseHref());

        $other = new UiPage($this->context->newPage());
        $other->page->setDefaultTimeout(10000);
        $otherDialogs = 0;
        $other->page->events()->onDialog(function ($dialog) use (&$otherDialogs): void {
            $otherDialogs++;
            $dialog->dismiss();
        });
        $other->goto(self::$baseUrl . '/');
        $other->waitForSelector('#tree .row');
        $other->locator('#tree .row')->filter(['hasText' => 'Second'])->click();
        $other->waitForSelector(self::CANVAS);

        $tab = $this->returnTab($this->addLibraryHash($token));

        $this->waitForStoredItems(1);
        $this->assertSame(0, $this->confirmCount());
        $this->assertSame(0, $otherDialogs, 'the other drawing tab shows no dialog');
        $this->waitForLibraryUnits(1);
        $other->click('.default-sidebar-trigger');
        $other->waitForSelector('.layer-ui__library');
        usleep(800000);
        $this->assertSame(0, $other->locator('.layer-ui__library .library-unit')->count(), 'only the tab with the token takes the library');
        $this->waitForClosedOrText($tab, 'You can close this tab', 4000);
    }

    public function testNoDrawingTabOpenShowsNotFound(): void
    {
        $this->context->addInitScript($this->stubScript());
        $tab = $this->returnTab($this->addLibraryHash('whatever'));

        $this->waitForStatusText($tab, 'Could not find the drawing tab', 5000);
        $this->assertSame([], $tab->pageErrors());
    }

    public function testReturnPageWithoutAddLibraryHashShowsNotFound(): void
    {
        $this->context->addInitScript($this->stubScript());

        foreach (['', '#', '#garbage', '#addLibrary=', '#token=abc'] as $hash) {
            $tab = $this->returnTab($hash);
            $this->waitForStatusText($tab, 'Could not find the drawing tab', 1500);
            $this->assertSame([], $tab->pageErrors(), "hash '$hash'");
            $this->assertSame([], (array) $tab->evaluate('() => window.__cspViolations || []'), "hash '$hash': no CSP violations");
            $tab->page->close();
        }
    }

    public function testReturnPageIsServedAsNoCacheHtml(): void
    {
        $this->page->goto(self::$baseUrl . '/accounts/login/');
        $headers = (array) $this->page->evaluate(
            '(path) => fetch(path, { cache: "no-store" }).then((r) => ({ status: r.status, cache: r.headers.get("cache-control"), type: r.headers.get("content-type") }))',
            self::$baseUrl . self::RETURN_PATH,
        );

        $this->assertSame(200, $headers['status']);
        $this->assertSame('no-cache', $headers['cache']);
        $this->assertStringStartsWith('text/html', (string) $headers['type']);
    }

    public function testDeepLinkAsksForConfirmationStoresLibraryAndShowsIt(): void
    {
        $this->context->addInitScript($this->stubScript());
        $board = Note::create(owner: $this->user, title: 'Board', body: self::RECT_SCENE, type: 'excalidraw');
        $this->openApp();

        $this->page->goto($this->deepLink((string) $board->id, self::PACK_URL));
        $this->page->waitForSelector(self::CANVAS);
        $this->waitForStoredItems(1);

        $this->assertSame(1, $this->confirmCount(), 'the confirm dialog appears once');
        $items = $this->storedLibraryItems();
        $this->assertSame('item-1', $items[0]['id']);
        $this->assertSame([], $this->page->pageErrors());

        $this->openLibrary();
        $this->page->waitForFunction('document.querySelectorAll(".layer-ui__library .library-unit").length === 1');
        $this->assertSame(1, $this->libraryUnits());
    }

    public function testStoredLibraryIsShownAfterReloadWithoutHash(): void
    {
        $this->context->addInitScript($this->stubScript());
        $board = Note::create(owner: $this->user, title: 'Board', body: self::RECT_SCENE, type: 'excalidraw');
        $this->openApp();
        $this->page->goto($this->deepLink((string) $board->id, self::PACK_URL));
        $this->page->waitForSelector(self::CANVAS);
        $this->waitForStoredItems(1);

        $this->page->goto(self::$baseUrl . '/notes/' . $board->id . '/');
        $this->page->waitForSelector(self::CANVAS);
        $this->openLibrary();

        $this->page->waitForFunction('document.querySelectorAll(".layer-ui__library .library-unit").length === 1');
        $this->assertSame(1, $this->confirmCount(), 'a plain reload does not ask again');
    }

    public function testDismissedConfirmStoresNothing(): void
    {
        $this->context->addInitScript($this->stubScript());
        $this->dialogAccept = false;
        $board = Note::create(owner: $this->user, title: 'Board', body: self::RECT_SCENE, type: 'excalidraw');
        $this->openApp();

        $this->page->goto($this->deepLink((string) $board->id, self::PACK_URL));
        $this->page->waitForSelector(self::CANVAS);
        $this->settle();
        $this->settle();

        $this->assertSame(1, $this->confirmCount());
        $this->assertSame([], $this->storedLibraryItems());
    }

    public function testLibraryOutsideExcalidrawIsRefused(): void
    {
        $this->context->addInitScript($this->stubScript());
        $board = Note::create(owner: $this->user, title: 'Board', body: self::RECT_SCENE, type: 'excalidraw');
        $this->openApp();

        $this->page->goto($this->deepLink((string) $board->id, self::EVIL_URL));
        $this->page->waitForSelector(self::CANVAS);
        $this->settle();
        $this->settle();

        $this->assertSame([], $this->storedLibraryItems());
        $this->assertNotContains(self::EVIL_URL, $this->fetchedUrls(), 'no request to a host outside excalidraw.com');
        $this->assertSame([], array_values(array_filter($this->fetchedUrls(), static fn (string $u): bool => str_starts_with($u, 'https://evil.example'))));
        $error = (string) $this->page->evaluate('() => document.querySelector(".Modal.Dialog[role=dialog]")?.textContent ?? ""');
        $this->assertStringContainsString('Invalid or disallowed library URL', $error, 'Excalidraw shows its error dialog');
        $this->assertSame([], $this->page->pageErrors());
    }

    public function testLibrarySavedOnTheServerShowsInAnotherDrawing(): void
    {
        $this->context->addInitScript($this->stubScript());
        Note::create(owner: $this->user, title: 'First', body: '', type: 'excalidraw');
        Note::create(owner: $this->user, title: 'Second', body: '', type: 'excalidraw');
        $this->openApp();
        $this->putLibraryFromPage([['id' => 'saved-1', 'status' => 'published', 'created' => 1, 'elements' => json_decode(self::RECT_SCENE, true)['elements']]]);

        $this->openDrawing('Second');
        $this->openLibrary();

        $this->page->waitForFunction('document.querySelectorAll(".layer-ui__library .library-unit").length === 1');
        $this->assertSame(0, $this->confirmCount(), 'a library already on the server is not asked for again');
    }

    public function testLibraryEditsPersistOnTheServer(): void
    {
        $this->context->addInitScript($this->stubScript());
        Note::create(owner: $this->user, title: 'Board', body: '', type: 'excalidraw');
        $this->openApp();
        $this->openDrawing('Board');
        $this->drawRectangle();

        $box = $this->page->locator(self::CANVAS)->boundingBox();
        $this->page->mouse()->click($box['x'] + 360, $box['y'] + 290, ['button' => 'right']);
        $this->page->locator('.context-menu li')->filter(['hasText' => 'Add to library'])->click();
        $this->waitForStoredItems(1, 2500);

        // Right after adding, Excalidraw itself lists the item twice until the panel is rebuilt; after a reload it
        // shows what the server holds.
        $this->page->reload();
        $this->page->waitForSelector(self::CANVAS);
        $this->openLibrary();
        $this->waitForLibraryUnits(1);
        $unit = $this->page->locator('.layer-ui__library .library-unit')->first();
        $unit->hover();
        $unit->locator('.Checkbox-box')->click();
        $this->page->locator('.layer-ui__library .dropdown-menu-button')->first()->click();
        $this->page->locator('.dropdown-menu-item')->filter(['hasText' => 'Remove'])->click();
        $this->page->locator('.Modal .Dialog__action-button--danger')->click();
        $this->waitForStoredItems(0, 2500);

        $this->assertSame([], $this->storedLibraryItems());
    }

    public function testNormalUseNeverRequestsTheLibraryHost(): void
    {
        $this->context->addInitScript($this->stubScript());
        Note::create(owner: $this->user, title: 'Board', body: self::RECT_SCENE, type: 'excalidraw');
        $this->openApp();
        $this->openDrawing('Board');
        $this->openLibrary();
        $this->drawRectangle();
        $this->settle();

        $this->assertSame([], $this->libraryHostRequests());
        $this->assertSame([], (array) $this->page->evaluate('() => window.__cspViolations || []'), 'no CSP violations');
        $this->assertSame([], $this->page->pageErrors());
    }
}
