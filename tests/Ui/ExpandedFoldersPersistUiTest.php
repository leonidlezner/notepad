<?php

declare(strict_types=1);

namespace Notebook\Tests\Ui;

// The set of expanded folders lives in localStorage under notebook:<userId>:expanded, so it is shared
// by all tabs of the browser and survives logout. Open note and selection stay in sessionStorage.
final class ExpandedFoldersPersistUiTest extends SelectionUiTestCase
{
    private function expandedKey(?User $user = null): string
    {
        return 'notebook:' . ($user ?? $this->user)->id . ':expanded';
    }

    /** @return list<string>|null The stored expanded ids, or null when nothing is stored. */
    private function storedExpanded(?User $user = null): ?array
    {
        $raw = $this->page->evaluate('key => localStorage.getItem(key)', $this->expandedKey($user));
        return $raw === null ? null : json_decode($raw, true);
    }

    private function openInNewTab(): UiPage
    {
        $tab = $this->context->newPage();
        $tab->setDefaultTimeout(10000);
        $tab->goto(self::$baseUrl . '/');
        $tab->waitForSelector('#tree .row');
        return new UiPage($tab);
    }

    public function test01ExpandedFolderSurvivesNewTabInSameBrowser(): void
    {
        $folder = Folder::create(owner: $this->user, name: 'F');
        Note::create(owner: $this->user, title: 'Inside', folder: $folder);
        $this->openApp();
        $this->row('F')->locator('.icon-chevron')->click();
        $this->row('Inside')->waitFor();
        $this->page->waitForFunction('localStorage.getItem(' . json_encode($this->expandedKey()) . ') !== null');

        $tab2 = $this->context->newPage();
        $tab2->setDefaultTimeout(10000);
        $tab2->goto(self::$baseUrl . '/');
        $tab2->waitForSelector('#tree .row');
        $tab2->locator('#tree .row')->filter(['hasText' => 'Inside'])->waitFor();
        $this->assertSame(1, $tab2->locator('#tree .row')->filter(['hasText' => 'Inside'])->count());
        $tab2->close();
    }

    public function test02CollapsedFolderStaysCollapsedInNewTab(): void
    {
        $folder = Folder::create(owner: $this->user, name: 'F');
        Note::create(owner: $this->user, title: 'Inside', folder: $folder);
        $this->openApp();
        $this->row('F')->locator('.icon-chevron')->click();
        $this->row('Inside')->waitFor();
        $this->row('F')->locator('.icon-chevron')->click();
        $this->page->waitForFunction('document.querySelectorAll("#tree .row").length === 1');
        $this->page->waitForFunction(
            'localStorage.getItem(' . json_encode($this->expandedKey()) . ') === "[]"'
        );

        $tab2 = $this->context->newPage();
        $tab2->setDefaultTimeout(10000);
        $tab2->goto(self::$baseUrl . '/');
        $tab2->waitForSelector('#tree .row');
        $tab2->locator('#tree .row')->filter(['hasText' => 'F'])->waitFor();
        usleep(self::DEBOUNCE_MS * 1000);
        $this->assertSame(0, $tab2->locator('#tree .row')->filter(['hasText' => 'Inside'])->count());
        $tab2->close();
    }

    public function test03ExpandedStateIsStoredPerUser(): void
    {
        $bob = User::create('bob', 'pw');
        $folder = Folder::create(owner: $this->user, name: 'AliceF');
        Note::create(owner: $this->user, title: 'AliceNote', folder: $folder);
        Folder::create(owner: $bob, name: 'BobF');
        $this->openApp();
        $this->row('AliceF')->locator('.icon-chevron')->click();
        $this->row('AliceNote')->waitFor();
        $this->page->waitForFunction('localStorage.getItem(' . json_encode($this->expandedKey()) . ') !== null');

        $this->assertSame([$folder->id], $this->storedExpanded());
        $this->assertNull($this->storedExpanded($bob));

        $this->page->click('#logout-form button');
        $this->page->waitForURL('**/accounts/login/');
        $this->login('bob', 'pw');
        $this->page->waitForSelector('#tree .row, #tree .empty-tree');
        $this->row('BobF')->waitFor();
        $this->page->waitForTimeout(self::DEBOUNCE_MS);
        $this->assertSame(0, $this->row('AliceNote')->count());
        $this->assertSame(0, $this->row('AliceF')->count());
        $this->assertNull($this->storedExpanded($bob));
    }

    public function test04LogoutWipesExpandedStateWithAllOtherStorage(): void
    {
        $folder = Folder::create(owner: $this->user, name: 'F');
        Note::create(owner: $this->user, title: 'Inside', folder: $folder);
        $this->openApp();
        $this->row('F')->locator('.icon-chevron')->click();
        $this->row('Inside')->waitFor();
        $this->page->waitForFunction('localStorage.getItem(' . json_encode($this->expandedKey()) . ') !== null');

        $this->page->click('#logout-form button');
        $this->page->waitForURL('**/accounts/login/');
        $this->assertNull($this->storedExpanded());
    }

    public function test05StaleFolderIdsAreIgnoredAndRemovedFromStorage(): void
    {
        $folder = Folder::create(owner: $this->user, name: 'F');
        Note::create(owner: $this->user, title: 'Inside', folder: $folder);
        $this->openApp();
        $stale = '00000000-0000-4000-8000-000000000000';
        $this->page->evaluate(
            'args => localStorage.setItem(args[0], JSON.stringify([args[1], args[2]]))',
            [$this->expandedKey(), $folder->id, $stale],
        );
        $this->page->reload();
        $this->page->waitForSelector('#tree .row');
        $this->row('Inside')->waitFor();
        $this->assertSame(1, $this->row('Inside')->count());
        $this->page->waitForFunction(
            'JSON.parse(localStorage.getItem(' . json_encode($this->expandedKey()) . ')).indexOf(' . json_encode($stale) . ') === -1'
        );
        $this->assertSame([$folder->id], $this->storedExpanded());
    }

    public function test06RevealOfRestoredSelectionWritesExpandedToStorage(): void
    {
        $folder = Folder::create(owner: $this->user, name: 'F');
        $note = Note::create(owner: $this->user, title: 'Inside', folder: $folder);
        $this->openApp();
        $this->page->evaluate(
            'args => sessionStorage.setItem(args[0], JSON.stringify({ expanded: [], selection: [{ type: "note", id: args[1] }], anchor: { type: "note", id: args[1] }, note: args[1] }))',
            ["notebook:{$this->user->id}:ui", $note->id],
        );
        $this->page->reload();
        $this->row('Inside')->waitFor();
        $this->page->waitForFunction('localStorage.getItem(' . json_encode($this->expandedKey()) . ') !== null');
        $this->assertSame([$folder->id], $this->storedExpanded());
    }

    public function test07CreatingNoteInCollapsedFolderWritesExpandedToStorage(): void
    {
        $folder = Folder::create(owner: $this->user, name: 'F');
        $this->openApp();
        $this->row('F')->click();
        $this->page->click('#btn-new-note');
        $this->row('Untitled')->waitFor();
        $this->page->waitForFunction('localStorage.getItem(' . json_encode($this->expandedKey()) . ') !== null');
        $this->assertSame([$folder->id], $this->storedExpanded());
    }
}
