<?php

declare(strict_types=1);

namespace Notebook\Tests\Ui;

use Playwright\Page\PageInterface;

// View state (open note, selection, anchor, expanded folders) is kept per tab in
// sessionStorage under notebook:<userId>:ui and restored after reload.
final class RestoreViewUiTest extends SelectionUiTestCase
{
    private function reloadTree(): void
    {
        $this->page->reload();
        $this->page->waitForSelector('#tree .row');
    }

    /** @return list<string> */
    private function uiKeys(?User $user = null): array
    {
        $id = ($user ?? $this->user)->id;
        return $this->page->evaluate(
            'prefix => Object.keys(sessionStorage).filter(k => k.startsWith(prefix))',
            "notebook:{$id}:",
        );
    }

    /** Starts collecting uncaught page errors; read them with pageErrors(). */
    private function startPageErrors(): void
    {
        $this->page->page->clearPageErrors();
    }

    public function test01ExpandedChainSelectionAndOpenNoteSurviveReload(): void
    {
        $outer = Folder::create(owner: $this->user, name: 'Outer');
        $inner = Folder::create(owner: $this->user, name: 'Inner', parent: $outer);
        Note::create(owner: $this->user, title: 'Deep', body: 'deep text', folder: $inner);
        $this->openApp();
        $this->row('Outer')->locator('.icon-chevron')->click();
        $this->row('Inner')->waitFor();
        $this->row('Inner')->locator('.icon-chevron')->click();
        $this->row('Deep')->click();
        $this->page->waitForSelector('#editor:not([hidden])');

        $this->reloadTree();
        $this->row('Deep')->waitFor();
        $this->assertTrue($this->row('Inner')->isVisible());
        $this->assertTrue($this->isSelected('Deep'));
        $this->page->waitForFunction('document.getElementById("title").value === "Deep"');
        $this->assertSame('Deep', $this->page->inputValue('#title'));
        $this->assertSame('deep text', $this->bodyText());
    }

    public function test02OpenNoteBecomesTheOnlySelectionAfterReloadAndIsTheAnchor(): void
    {
        for ($i = 1; $i <= 5; $i++) {
            Note::create(owner: $this->user, title: "N$i", body: "body $i");
        }
        $this->openApp();
        $this->row('N2')->click();
        $this->page->waitForSelector('#editor:not([hidden])');
        $this->shiftClick('N3');
        $this->page->settle();
        $this->assertSame(['N2', 'N3'], $this->sortedSelectedNames());

        $this->reloadTree();
        $this->row('N1')->waitFor();
        $this->assertSame(['N2'], $this->sortedSelectedNames());
        $this->page->waitForFunction('document.getElementById("title").value === "N2"');
        $this->assertSame('N2', $this->page->inputValue('#title'));
        // Anchor is N2: shift-click N5 selects N2..N5, not N3..N5.
        $this->shiftClick('N5');
        $this->assertSame(['N2', 'N3', 'N4', 'N5'], $this->sortedSelectedNames());
    }

    public function test03ExpandedFoldersRestoredAndCollapsedStayCollapsed(): void
    {
        $a = Folder::create(owner: $this->user, name: 'A');
        $b = Folder::create(owner: $this->user, name: 'B');
        Note::create(owner: $this->user, title: 'a1', folder: $a);
        Note::create(owner: $this->user, title: 'b1', folder: $b);
        $this->openApp();
        $this->row('A')->locator('.icon-chevron')->click();
        $this->row('a1')->waitFor();
        $this->row('B')->locator('.icon-chevron')->click();
        $this->row('b1')->waitFor();
        $this->row('B')->locator('.icon-chevron')->click();
        $this->page->waitForFunction('document.querySelectorAll("#tree .row").length === 3');

        $this->reloadTree();
        $this->row('a1')->waitFor();
        $this->assertSame(0, $this->row('b1')->count());
        $this->assertSame(1, $this->row('a1')->count());
    }

    public function test04UnsavedDraftPromptAppearsAfterReload(): void
    {
        $note = Note::create(owner: $this->user, title: 'T', body: 'server');
        $this->openApp();
        $this->row('T')->click();
        $this->page->waitForSelector('#editor:not([hidden])');
        $this->page->fill('#body', 'unsaved local');
        $this->page->waitForFunction('Object.keys(localStorage).some(k => k.includes(":draft:"))');
        $this->dialogs = [];

        $this->reloadTree();
        $this->row('T')->waitFor();
        $this->page->waitForFunction('document.getElementById("editor").hidden === false');
        $this->page->waitForTimeout(self::DEBOUNCE_MS);
        $prompts = array_filter($this->dialogs, static fn ($d) => str_contains($d[1], 'newer unsaved version'));
        $this->assertCount(1, $prompts);
        $this->assertSame('unsaved local', $this->bodyText());
        $this->assertSame('server', $note->body);
    }

    public function test05DeletedItemsAreSkippedOnReloadWithoutErrors(): void
    {
        $a = Note::create(owner: $this->user, title: 'A', body: 'a');
        Note::create(owner: $this->user, title: 'C', body: 'c');
        $folder = Folder::create(owner: $this->user, name: 'Gone');
        $this->openApp();
        $this->row('A')->click();
        $this->page->waitForSelector('#editor:not([hidden])');
        $this->ctrlClick('Gone');
        $this->ctrlClick('C');
        $this->page->settle();
        $this->startPageErrors();

        $a->delete();
        $folder->delete();
        $this->reloadTree();
        $this->row('C')->waitFor();
        $this->page->waitForTimeout(self::DEBOUNCE_MS);
        $this->assertSame([], $this->page->pageErrors());
        $this->assertSame(0, $this->row('A')->count());
        $this->assertSame(0, $this->row('Gone')->count());
        $this->assertTrue($this->page->locator('#editor')->isHidden());
        $this->assertSame(['C'], $this->selectedNames());
    }

    public function test06LogoutClearsViewStateAndNextLoginStartsEmpty(): void
    {
        $folder = Folder::create(owner: $this->user, name: 'F');
        Note::create(owner: $this->user, title: 'Inside', folder: $folder);
        $this->openApp();
        $this->row('F')->locator('.icon-chevron')->click();
        $this->row('Inside')->click();
        $this->page->waitForSelector('#editor:not([hidden])');
        $this->page->waitForFunction(
            "Object.keys(sessionStorage).some(k => k.startsWith(\"notebook:{$this->user->id}:\"))"
        );

        $this->page->click('#logout-form button');
        $this->page->waitForURL('**/accounts/login/');
        $this->assertSame([], $this->uiKeys());

        $this->login();
        $this->page->waitForSelector('#tree');
        $this->page->waitForTimeout(self::DEBOUNCE_MS);
        $this->assertSame(1, $this->row('F')->count());
        $this->assertSame(0, $this->row('Inside')->count());
        $this->assertTrue($this->page->locator('#editor')->isHidden());
        $this->assertSame([], $this->selectedNames());
    }

    public function test06bOtherUserOnSameBrowserSeesNoViewState(): void
    {
        $bob = User::create('bob', 'pw');
        $folder = Folder::create(owner: $this->user, name: 'AliceF');
        Note::create(owner: $this->user, title: 'AliceNote', folder: $folder);
        $this->openApp();
        $this->row('AliceF')->locator('.icon-chevron')->click();
        $this->row('AliceNote')->click();
        $this->page->waitForSelector('#editor:not([hidden])');

        $this->page->click('#logout-form button');
        $this->page->waitForURL('**/accounts/login/');
        $this->login('bob', 'pw');
        $this->page->waitForSelector('#tree');
        $this->page->waitForTimeout(self::DEBOUNCE_MS);
        $this->assertSame(0, $this->row('AliceNote')->count());
        $this->assertSame(0, $this->row('AliceF')->count());
        $this->assertTrue($this->page->locator('#editor')->isHidden());
        $this->assertSame([], $this->uiKeys($bob));
    }

    public function test07CorruptStorageValueLoadsWithEmptyState(): void
    {
        Note::create(owner: $this->user, title: 'N', body: 'n');
        $this->openApp();
        $this->page->evaluate(
            "key => sessionStorage.setItem(key, '{not valid json')",
            "notebook:{$this->user->id}:ui",
        );
        $this->startPageErrors();
        $this->reloadTree();
        $this->row('N')->waitFor();
        $this->page->waitForTimeout(self::DEBOUNCE_MS);
        $this->assertSame([], $this->page->pageErrors());
        $this->assertTrue($this->page->locator('#editor')->isHidden());
        $this->assertSame([], $this->selectedNames());
    }

    public function test08SecondTabSharesExpandedFoldersButNotSelectionOrNote(): void
    {
        $folder = Folder::create(owner: $this->user, name: 'F');
        Note::create(owner: $this->user, title: 'Inside', folder: $folder);
        Note::create(owner: $this->user, title: 'Other');
        $this->openApp();
        $this->row('F')->locator('.icon-chevron')->click();
        $this->row('Inside')->click();
        $this->page->waitForSelector('#editor:not([hidden])');
        $this->ctrlClick('Other');
        $this->page->settle();

        $tab2 = $this->context->newPage();
        $tab2->setDefaultTimeout(10000);
        $tab2->goto(self::$baseUrl . '/');
        $tab2->waitForSelector('#tree .row');
        usleep(self::DEBOUNCE_MS * 1000);
        $this->assertSame(1, $tab2->locator('#tree .row')->filter(['hasText' => 'Inside'])->count());
        $this->assertSame(0, $tab2->locator('#tree .row.selected')->count());
        $this->assertTrue($tab2->locator('#editor')->isHidden());
        $tab2->close();
    }
}
