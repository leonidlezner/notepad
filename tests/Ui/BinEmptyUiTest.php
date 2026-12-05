<?php

declare(strict_types=1);

namespace Notebook\Tests\Ui;

/**
 * "Empty bin" in the UI: #btn-empty-bin in the bin header (right-aligned next to the toggle, Tab-focusable,
 * visible while the bin has entries, collapsed or not), a confirm that counts the bin entries, cancel changes
 * nothing, accept removes the binned rows for good, a read-only binned note is closed, the button neither
 * resizes the bin nor toggles it, compact layout keeps it reachable, and an unreachable server shows
 * "Server not reachable".
 */
final class BinEmptyUiTest extends BinUiTestCase
{
    private const BUTTON_TEXT = 'Empty bin';
    private const CONFIRM = 'Permanently delete everything in the bin (2 item(s))? This cannot be undone.';

    private function binHeight(): float
    {
        return (float) $this->page->evaluate('() => document.getElementById("bin").getBoundingClientRect().height');
    }

    private function focusDivider(): void
    {
        $this->page->evaluate('() => document.getElementById("bin-divider").focus()');
    }

    /** Two binned entries: a note and a folder with an inner note (the entry count is 2, the rows are 3). */
    private function seedTwoBinEntries(): void
    {
        Note::create(owner: $this->user, title: 'Loose', deletedAt: self::T_NEW);
        $folder = Folder::create(owner: $this->user, name: 'Old', deletedAt: self::T_OLD);
        Note::create(owner: $this->user, title: 'Inner', folder: $folder, deletedAt: self::T_OLD);
    }

    private function binnedRows(): int
    {
        return Note::count(binned: true) + Folder::count(binned: true);
    }

    private function statusIs(string $text, bool $error): bool
    {
        return (bool) $this->page->evaluate(
            '(a) => { const s = document.getElementById("status"); return s.textContent === a[0] && s.classList.contains("error") === a[1]; }',
            [$text, $error],
        );
    }

    private function waitForStatus(string $text, bool $error): void
    {
        $this->page->waitForFunction(
            '(a) => { const s = document.getElementById("status"); return s.textContent === a[0] && s.classList.contains("error") === a[1]; }',
            [$text, $error],
        );
    }

    private function assertNoPageErrors(): void
    {
        $this->assertSame([], $this->page->pageErrors(), 'an unreachable server must not throw into the page');
    }

    public function testEmptyBinButtonIsInTheBinHeaderNotTheDivider(): void
    {
        $this->seedTwoBinEntries();
        $this->openApp();

        $parent = (string) $this->page->evaluate('() => document.getElementById("btn-empty-bin")?.parentElement?.id ?? null');
        $this->assertSame('bin-header', $parent, '#btn-empty-bin must be a direct child of #bin-header');
        $this->assertFalse((bool) $this->page->evaluate('() => !!document.querySelector("#bin-divider button")'), 'the divider holds no button');
        $this->assertFalse((bool) $this->page->evaluate('() => !!document.querySelector("#bin-toggle #btn-empty-bin")'), 'the button is not nested in the toggle');
        $this->assertSame('button', (string) $this->page->evaluate('() => document.getElementById("btn-empty-bin").tagName.toLowerCase()'));
        $this->assertSame(self::BUTTON_TEXT, trim($this->page->locator('#btn-empty-bin')->innerText()));
    }

    public function testEmptyBinButtonIsRightAlignedInTheBinHeader(): void
    {
        $this->seedTwoBinEntries();
        $this->openApp();

        $geometry = $this->page->evaluate(
            '() => { const b = document.getElementById("btn-empty-bin")?.getBoundingClientRect(); const h = document.getElementById("bin-header")?.getBoundingClientRect(); const t = document.getElementById("bin-toggle")?.getBoundingClientRect();'
            . ' return b && h && t ? { bLeft: b.left, bRight: b.right, hRight: h.right, tRight: t.right } : null; }'
        );
        $this->assertIsArray($geometry, '#bin-header, #bin-toggle and #btn-empty-bin must exist');
        $this->assertEqualsWithDelta($geometry['hRight'], $geometry['bRight'], 3.0, 'the button is flush with the header\'s right edge');
        $this->assertGreaterThanOrEqual($geometry['tRight'], $geometry['bLeft'], 'the button sits to the right of the toggle');
    }

    public function testEmptyBinButtonIsVisibleWhenTheBinHasEntriesEvenWhenCollapsed(): void
    {
        Note::create(owner: $this->user, title: 'Gone', deletedAt: self::T_NEW);
        $this->openApp();

        $this->assertTrue($this->visible('#bin-divider'), 'control: the divider is shown for a non-empty bin');
        $this->assertTrue($this->visible('#btn-empty-bin'), 'the button is shown while the bin is expanded');

        $this->page->click('#bin-toggle');
        $this->page->waitForFunction('document.getElementById("bin-toggle").getAttribute("aria-expanded") === "false"');
        $this->assertTrue($this->visible('#btn-empty-bin'), 'the button stays visible while the bin is collapsed');
        $this->assertFalse($this->visible('#bin-divider'), 'control: the divider is hidden when the bin is collapsed');
    }

    public function testClickingTheButtonDoesNotToggleCollapse(): void
    {
        $this->seedTwoBinEntries();
        $this->openApp();
        $this->dialogAccept = false;

        $this->page->click('#btn-empty-bin');
        $this->page->waitForTimeout(300);

        $this->assertSame('true', $this->page->locator('#bin-toggle')->getAttribute('aria-expanded'), 'the bin stays expanded');
        $this->assertSame(1, count($this->dialogs), 'the click opened the confirm only');
    }

    public function testEmptyBinButtonIsHiddenForAnEmptyBin(): void
    {
        Note::create(owner: $this->user, title: 'Alive');
        $this->openApp();

        $this->assertFalse($this->visible('#bin-divider'), 'control: no divider for an empty bin');
        $this->assertFalse($this->visible('#btn-empty-bin'), 'no button for an empty bin');
    }

    public function testEmptyBinButtonIsReachableWithTabAfterTheToggle(): void
    {
        $this->seedTwoBinEntries();
        $this->openApp();
        $this->page->evaluate('() => document.getElementById("bin-toggle").focus()');

        $this->page->keyboard()->press('Tab');

        $this->assertSame('btn-empty-bin', (string) $this->page->evaluate('() => document.activeElement?.id'));
    }

    public function testCancelledEmptyBinChangesNothing(): void
    {
        $this->seedTwoBinEntries();
        Note::create(owner: $this->user, title: 'Alive', body: 'a');
        $this->openApp();
        $this->dialogAccept = false;

        $this->page->click('#btn-empty-bin');
        $this->page->waitForTimeout(300);

        $this->assertSame(self::CONFIRM, $this->lastDialogMessage());
        $this->assertSame('2', $this->binCount());
        $this->assertSame(1, $this->binRow('Loose')->count());
        $this->assertSame(1, $this->binRow('Old')->count());
        $this->assertSame(3, $this->binnedRows(), 'cancel removes nothing from the database');
        $this->assertSame(1, Note::count(title: 'Alive', deleted_at: null));
        $this->assertFalse($this->statusIs('Bin emptied', false));
    }

    public function testConfirmCountsTheBinEntriesShownInTheCount(): void
    {
        $this->seedTwoBinEntries();
        $this->openApp();
        $this->dialogAccept = false;

        $this->page->click('#btn-empty-bin');
        $this->page->waitForTimeout(300);

        $this->assertSame(self::CONFIRM, $this->lastDialogMessage());
        $this->assertSame(1, count($this->dialogs), 'exactly one confirm');
        $this->assertSame('confirm', $this->dialogs[0][0]);
    }

    public function testAcceptedEmptyBinEmptiesTheBinAtOnceAndKeepsLiveItems(): void
    {
        $this->seedTwoBinEntries();
        Note::create(owner: $this->user, title: 'Alive', body: 'a');
        $this->openApp();

        $this->page->click('#btn-empty-bin');
        $this->binRow('Loose')->waitFor(['state' => 'detached']);

        $this->assertSame([], $this->binLabels());
        $this->assertSame('0', $this->binCount());
        $this->assertSame(1, $this->page->locator('#bin-list .empty-bin')->count(), 'the empty hint is shown');
        $this->assertSame('Bin is empty', trim($this->page->locator('#bin-list .empty-bin')->innerText()));
        $this->assertFalse($this->visible('#bin-divider'), 'the divider is hidden for an empty bin');
        $this->assertFalse($this->visible('#btn-empty-bin'), 'the button is hidden for an empty bin');
        $this->assertSame(1, $this->row('Alive')->count(), 'live items stay in the tree');
        $this->waitForStatus('Bin emptied', false);
    }

    public function testAcceptedEmptyBinRemovesTheBinnedRowsForGood(): void
    {
        $this->seedTwoBinEntries();
        Note::create(owner: $this->user, title: 'Alive', body: 'a');
        $this->openApp();

        $this->page->click('#btn-empty-bin');
        $this->waitForStatus('Bin emptied', false);

        $this->assertSame(0, $this->binnedRows(), 'the binned folder and notes are gone from the database');
        $this->assertSame(1, Note::count(title: 'Alive', deleted_at: null));
        $this->reloadApp();
        $this->assertSame('0', $this->binCount(), 'the bin stays empty after a reload');
        $this->assertSame(1, $this->row('Alive')->count());
    }

    public function testEmptyingTheBinWhileABinnedNoteIsOpenClosesTheEditor(): void
    {
        $note = Note::create(owner: $this->user, title: 'Gone', body: 'Old body', deletedAt: self::T_NEW);
        $this->openApp();
        $this->openBinNote('Gone');
        $this->assertSame('/notes/' . $note->id . '/', $this->path(), 'control: the binned note is open');

        $this->page->click('#btn-empty-bin');

        $this->page->waitForFunction('location.pathname === "/"');
        $this->page->waitForFunction(self::BANNER_HIDDEN);
        $this->assertTrue($this->page->locator('#editor')->isHidden(), 'the editor is closed');
        $this->assertSame('/', $this->path());
        $this->assertSame(0, Note::count(binned: true));
    }

    public function testClickingTheButtonDoesNotResizeTheBinOrStartADrag(): void
    {
        $this->seedTwoBinEntries();
        $this->openApp();
        $height = $this->binHeight();
        $stored = $this->storedValue($this->binKey());
        $this->dialogAccept = false;
        $box = $this->page->evaluate('() => document.getElementById("btn-empty-bin")?.getBoundingClientRect().toJSON() ?? null');
        $this->assertIsArray($box, '#btn-empty-bin must exist');
        [$x, $y] = $this->center($box);

        $this->page->mouse()->move($x, $y);
        $this->page->mouse()->down();
        $this->page->mouse()->move($x, $y - 60, ['steps' => 8]);
        $this->page->mouse()->up();
        $this->page->waitForTimeout(200);

        $this->assertEqualsWithDelta($height, $this->binHeight(), 2.0, 'a press on the button must not resize the bin');
        $this->assertSame($stored, $this->storedValue($this->binKey()), 'no bin state is stored by a press on the button');
        $this->assertSame(3, $this->binnedRows(), 'the drag ended on a cancelled confirm, nothing is removed');
    }

    public function testArrowKeysOnTheFocusedButtonDoNotResizeTheBin(): void
    {
        $this->seedTwoBinEntries();
        $this->openApp();
        $this->page->evaluate('() => document.getElementById("btn-empty-bin").focus()');
        $this->assertSame('btn-empty-bin', (string) $this->page->evaluate('() => document.activeElement?.id'), 'control: the button has focus');
        $height = $this->binHeight();
        $this->dialogAccept = false;

        $this->page->keyboard()->press('ArrowUp');
        $this->page->keyboard()->press('ArrowUp');
        $this->page->keyboard()->press('ArrowDown');
        $this->page->waitForTimeout(100);

        $this->assertEqualsWithDelta($height, $this->binHeight(), 1.0, 'arrow keys on the button must not resize the bin');
        $this->assertSame('btn-empty-bin', (string) $this->page->evaluate('() => document.activeElement?.id'));
    }

    public function testEmptyBinButtonFitsTheCompactOverlay(): void
    {
        $this->seedTwoBinEntries();
        $this->page->page->setViewportSize(600, 800);
        $this->openApp();
        $this->page->click('#btn-sidebar');
        $this->page->waitForFunction('document.getElementById("sidebar").getClientRects().length > 0');

        $this->assertTrue($this->visible('#btn-empty-bin'), 'the button is visible in the overlay');
        $box = $this->page->evaluate('() => document.getElementById("btn-empty-bin")?.getBoundingClientRect().toJSON() ?? null');
        $this->assertIsArray($box, '#btn-empty-bin must exist');
        $this->assertGreaterThanOrEqual(40, $box['height'], 'the button must be at least 40px high');
        $hit = $this->page->evaluate(
            '([x, y]) => !!document.elementFromPoint(x, y)?.closest("#btn-empty-bin")',
            $this->center($box),
        );
        $this->assertTrue((bool) $hit, 'nothing covers the button in the overlay');
    }

    public function testEmptyBinButtonFitsTheCompactOverlayWhenTheBinIsCollapsed(): void
    {
        $this->seedTwoBinEntries();
        $this->page->page->setViewportSize(600, 800);
        $this->openApp();
        $this->page->click('#btn-sidebar');
        $this->page->waitForFunction('document.getElementById("sidebar").getClientRects().length > 0');
        $this->page->click('#bin-toggle');
        $this->page->waitForFunction('document.getElementById("bin-toggle").getAttribute("aria-expanded") === "false"');

        $this->assertTrue($this->visible('#btn-empty-bin'), 'the button stays visible in the overlay while the bin is collapsed');
        $box = $this->page->evaluate('() => document.getElementById("btn-empty-bin")?.getBoundingClientRect().toJSON() ?? null');
        $this->assertIsArray($box, '#btn-empty-bin must exist');
        $this->assertGreaterThanOrEqual(40, $box['height'], 'the button must be at least 40px high');
    }

    public function testEmptyBinWithAnUnreachableServerShowsServerNotReachable(): void
    {
        $this->seedTwoBinEntries();
        $this->openApp();
        $this->page->page->clearPageErrors();
        $this->context->setOffline(true);

        $this->page->click('#btn-empty-bin');
        $this->waitForStatus('Server not reachable', true);

        $this->assertNoPageErrors();
        $this->assertSame(3, $this->binnedRows(), 'nothing is removed when the server is unreachable');
        $this->context->setOffline(false);
    }
}
