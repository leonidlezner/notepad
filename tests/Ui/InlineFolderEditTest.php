<?php

declare(strict_types=1);

namespace Notebook\Tests\Ui;

/**
 * Folder names edited inline in the tree (docs/issues/inline-folder-edit.md, acceptance criteria 1-9).
 *
 * The inline input is the only `input` inside a tree row: `#tree .row input`. Rename puts it on the folder row
 * in place of the label, New folder puts an empty placeholder row with that input at the top of the target.
 * Write requests are recorded through a fetch wrapper ("PATCH /api/folders/3/"), so "no request" is observable.
 */
final class InlineFolderEditTest extends UiTestCase
{
    private const INPUT = '#tree .row input';

    private function recordWrites(): void
    {
        $this->page->evaluate(
            '() => { window.__writes = []; const f = window.fetch.bind(window); window.fetch = (url, options = {}) => { if (options.method && options.method !== "GET") window.__writes.push(options.method + " " + url); return f(url, options); }; }'
        );
    }

    /** @return list<string> */
    private function writes(): array
    {
        return $this->page->evaluate('() => window.__writes');
    }

    private function inputCount(): int
    {
        return (int) $this->page->evaluate('() => document.querySelectorAll("#tree .row input").length');
    }

    private function waitForNoInput(): void
    {
        $this->page->waitForFunction('document.querySelectorAll("#tree .row input").length === 0');
    }

    /** Tree rows top to bottom: the label, or "<input>" for the row that is being edited. */
    private function rowLabels(): array
    {
        return $this->page->evaluate(
            '() => [...document.querySelectorAll("#tree .row")].map((r) => r.querySelector("input") ? "<input>" : r.querySelector(".label").textContent)'
        );
    }

    /** @return array{value: string, start: int, end: int, focused: bool, maxlength: ?string, placeholder: ?string} */
    private function inputState(): array
    {
        return $this->page->evaluate(
            '() => { const i = document.querySelector("#tree .row input"); return { value: i.value, start: i.selectionStart, end: i.selectionEnd, focused: document.activeElement === i, maxlength: i.getAttribute("maxlength"), placeholder: i.getAttribute("placeholder") }; }'
        );
    }

    private function selectedRowCount(): int
    {
        return (int) $this->page->evaluate('() => document.querySelectorAll("#tree .row.selected").length');
    }

    private function waitForStatus(string $text): void
    {
        $this->page->waitForFunction('document.getElementById("status").textContent.includes(' . json_encode($text) . ')');
    }

    private function menuOpen(): bool
    {
        return (bool) $this->page->evaluate('() => !!document.querySelector("#ctx-menu:not([hidden])")');
    }

    /** Marks the folder as deleted in the database only, so the open tree still shows it. */
    private function deleteFolderBehindTheUi(string $name): void
    {
        $stmt = Db::pdo()->prepare('UPDATE folders SET deleted_at = NOW() WHERE name = ?');
        $stmt->execute([$name]);
    }

    /** Runs the app's own emitter (the same module instance as main.js), e.g. 'tree:reload'. */
    private function emitEvent(string $name): void
    {
        $this->page->evaluate(
            'async (name) => { const events = await import(new URL("/static/notes/js/events.js", location.href).href); await events.emitAsync(name); return true; }',
            $name,
        );
    }

    private function rightClickRow(string $text): void
    {
        $this->row($text)->click(['button' => 'right']);
        $this->page->waitForSelector('#ctx-menu:not([hidden])');
    }

    /** Starts a rename of the single selected folder from the toolbar and waits for the input. */
    private function startToolbarRename(): void
    {
        $this->page->click('#btn-rename');
        $this->page->waitForSelector(self::INPUT);
    }

    // Rename (criteria 1-3)

    public function testToolbarRenameShowsFocusedInputWithFullNameSelected(): void
    {
        Folder::create(owner: $this->user, name: 'Old');
        $this->openApp();
        $this->row('Old')->click();
        $this->recordWrites();

        $this->startToolbarRename();

        $state = $this->inputState();
        $this->assertSame('Old', $state['value']);
        $this->assertSame([0, 3], [$state['start'], $state['end']], 'the full name is selected');
        $this->assertTrue($state['focused'], 'the input has the focus');
        $this->assertSame('255', $state['maxlength']);
        $this->assertSame([], $this->dialogTypes(), 'no dialog');

        $this->typeFolderName('Renamed');

        $this->row('Renamed')->waitFor();
        $this->assertSame([], $this->dialogTypes());
        $this->assertTrue($this->isSelected('Renamed'), 'the folder keeps its selection');
        $this->assertSame('Renamed', Folder::get(name: 'Renamed')->name);
        $this->assertSame(['PATCH /api/folders/' . Folder::get(name: 'Renamed')->id . '/'], $this->writes());
    }

    public function testContextMenuRenameShowsInlineInputWithoutDialog(): void
    {
        Folder::create(owner: $this->user, name: 'Old');
        $this->openApp();
        $this->rightClickRow('Old');

        $this->page->click('#ctx-rename');

        $this->page->waitForSelector(self::INPUT);
        $state = $this->inputState();
        $this->assertSame('Old', $state['value']);
        $this->assertSame([0, 3], [$state['start'], $state['end']], 'the full name is selected');
        $this->assertTrue($state['focused']);
        $this->assertSame([], $this->dialogTypes(), 'no dialog');

        $this->typeFolderName('Renamed');

        $this->row('Renamed')->waitFor();
        $this->assertSame('Renamed', Folder::get(name: 'Renamed')->name);
        $this->assertSame([], $this->dialogTypes());
    }

    public function testEnterCommitsOnceAndTheFollowingBlurSendsNothing(): void
    {
        Folder::create(owner: $this->user, name: 'Old');
        $this->openApp();
        $this->row('Old')->click();
        $this->startToolbarRename();
        $this->recordWrites();

        $this->typeFolderName('New');

        $this->row('New')->waitFor();
        $this->waitForNoInput();
        $this->page->waitForTimeout(300);
        $this->assertSame(1, count($this->writes()), 'one PATCH only');
        $this->assertStringStartsWith('PATCH ', $this->writes()[0]);
    }

    public function testEscapeCancelsRenameWithoutRequest(): void
    {
        $folder = Folder::create(owner: $this->user, name: 'Old');
        $this->openApp();
        $this->row('Old')->click();
        $this->startToolbarRename();
        $this->recordWrites();
        $this->page->fill(self::INPUT, 'Changed');

        $this->page->keyboard()->press('Escape');

        $this->waitForNoInput();
        $this->assertSame(['Old'], $this->rowLabels());
        $this->assertSame([], $this->writes());
        $folder->refreshFromDb();
        $this->assertSame('Old', $folder->name);
    }

    public function testUnchangedNameSendsNoRequestAndRestoresLabel(): void
    {
        Folder::create(owner: $this->user, name: 'Old');
        $this->openApp();
        $this->row('Old')->click();
        $this->startToolbarRename();
        $this->recordWrites();

        $this->page->keyboard()->press('Enter');

        $this->waitForNoInput();
        $this->row('Old')->waitFor();
        $this->page->waitForTimeout(200);
        $this->assertSame([], $this->writes());
    }

    public function testEmptyOrWhitespaceNameSendsNoRequestAndRestoresLabel(): void
    {
        Folder::create(owner: $this->user, name: 'Old');
        $this->openApp();
        $this->row('Old')->click();
        $this->startToolbarRename();
        $this->recordWrites();

        $this->typeFolderName('   ');

        $this->waitForNoInput();
        $this->row('Old')->waitFor();
        $this->page->waitForTimeout(200);
        $this->assertSame([], $this->writes());
        $this->assertSame('Old', Folder::get(name: 'Old')->name);
    }

    public function testBlurCommitsChangedName(): void
    {
        Folder::create(owner: $this->user, name: 'Old');
        $this->openApp();
        $this->row('Old')->click();
        $this->startToolbarRename();
        $this->recordWrites();
        $this->page->fill(self::INPUT, 'Blurred');

        $this->page->click('#empty');

        $this->row('Blurred')->waitFor();
        $this->waitForNoInput();
        $this->assertSame('Blurred', Folder::get(name: 'Blurred')->name);
        $this->assertSame(1, count($this->writes()));
    }

    public function testBlurWithUnchangedNameSendsNoRequest(): void
    {
        Folder::create(owner: $this->user, name: 'Old');
        $this->openApp();
        $this->row('Old')->click();
        $this->startToolbarRename();
        $this->recordWrites();

        $this->page->click('#empty');

        $this->waitForNoInput();
        $this->row('Old')->waitFor();
        $this->page->waitForTimeout(200);
        $this->assertSame([], $this->writes());
    }

    public function testFailedRenameRestoresOldNameAndShowsStatus(): void
    {
        Folder::create(owner: $this->user, name: 'Old');
        $this->openApp();
        $this->row('Old')->click();
        $this->startToolbarRename();
        $this->deleteFolderBehindTheUi('Old');

        $this->typeFolderName('New');

        $this->waitForStatus('Could not rename the folder');
        $this->waitForNoInput();
        $this->assertSame(['Old'], $this->rowLabels());
    }

    // Create (criteria 4-5)

    public function testNewFolderAtTopLevelShowsPlaceholderAtTopWithEmptyInput(): void
    {
        Folder::create(owner: $this->user, name: 'Zed');
        Note::create(owner: $this->user, title: 'Apple');
        $this->openApp();

        $this->clickCreate('folder');

        $this->page->waitForSelector(self::INPUT);
        $state = $this->inputState();
        $this->assertSame('', $state['value']);
        $this->assertSame('Folder name', $state['placeholder']);
        $this->assertSame('255', $state['maxlength']);
        $this->assertTrue($state['focused']);
        $this->assertSame('<input>', $this->rowLabels()[0], 'the placeholder is the first row');
        $this->assertSame(3, count($this->rowLabels()));
        $this->assertSame([], $this->dialogTypes());
    }

    public function testNewFolderInsideSelectedFolderPlacesPlaceholderAtTopOfChildren(): void
    {
        $folder = Folder::create(owner: $this->user, name: 'F');
        Note::create(owner: $this->user, title: 'Inside', folder: $folder);
        $this->openApp();
        $this->row('F')->locator('.icon-chevron')->click();
        $this->row('Inside')->waitFor();
        $this->row('F')->locator('.label')->click();

        $this->clickCreate('folder');

        $this->page->waitForSelector(self::INPUT);
        $this->assertSame(['F', '<input>', 'Inside'], $this->rowLabels());
    }

    public function testNewFolderInCollapsedSelectedFolderExpandsIt(): void
    {
        $folder = Folder::create(owner: $this->user, name: 'F');
        Note::create(owner: $this->user, title: 'Inside', folder: $folder);
        $this->openApp();
        $this->row('F')->locator('.label')->click();
        $this->assertSame(0, $this->row('Inside')->count());

        $this->clickCreate('folder');

        $this->page->waitForSelector(self::INPUT);
        $this->assertSame(['F', '<input>', 'Inside'], $this->rowLabels(), 'the target is expanded');
    }

    public function testEnterCreatesFolderSelectsItAndSortsIt(): void
    {
        Folder::create(owner: $this->user, name: 'Zed');
        $this->openApp();
        $this->recordWrites();
        $this->clickCreate('folder');

        $this->typeFolderName('Abc');

        $this->row('Abc')->waitFor();
        $created = Folder::get(name: 'Abc');
        $this->assertNull($created->parentId);
        $this->assertTrue($this->isSelected('Abc'));
        $this->assertSame(['Abc', 'Zed'], $this->rowLabels(), 'shown in its sorted place');
        $this->waitForNoInput();
        $this->assertSame(['POST /api/folders/'], $this->writes());
    }

    public function testEscapeRemovesPlaceholderWithoutRequest(): void
    {
        $this->openApp();
        $this->recordWrites();
        $this->clickCreate('folder');
        $this->page->waitForSelector(self::INPUT);

        $this->page->keyboard()->press('Escape');

        $this->waitForNoInput();
        $this->assertSame([], $this->writes());
        $this->assertSame(0, Folder::count());
    }

    public function testEmptyNameRemovesPlaceholderWithoutRequest(): void
    {
        $this->openApp();
        $this->recordWrites();
        $this->clickCreate('folder');

        $this->typeFolderName('   ');

        $this->waitForNoInput();
        $this->page->waitForTimeout(200);
        $this->assertSame([], $this->writes());
        $this->assertSame(0, Folder::count());
    }

    public function testBlurWithEmptyNameRemovesPlaceholderWithoutRequest(): void
    {
        $this->openApp();
        $this->recordWrites();
        $this->clickCreate('folder');
        $this->page->waitForSelector(self::INPUT);

        $this->page->click('#empty');

        $this->waitForNoInput();
        $this->page->waitForTimeout(200);
        $this->assertSame([], $this->writes());
        $this->assertSame(0, Folder::count());
    }

    public function testBlurWithTextCreatesFolder(): void
    {
        $this->openApp();
        $this->recordWrites();
        $this->clickCreate('folder');
        $this->page->waitForSelector(self::INPUT);
        $this->page->fill(self::INPUT, 'Blurry');

        $this->page->click('#empty');

        $this->row('Blurry')->waitFor();
        $this->assertSame('Blurry', Folder::get(name: 'Blurry')->name);
        $this->assertSame(['POST /api/folders/'], $this->writes());
    }

    public function testFailedCreateRemovesPlaceholderAndShowsStatus(): void
    {
        $folder = Folder::create(owner: $this->user, name: 'Target');
        $this->openApp();
        $this->row('Target')->locator('.label')->click();
        $this->deleteFolderBehindTheUi('Target');

        $this->clickCreate('folder');
        $this->typeFolderName('Nope');

        $this->waitForStatus('Could not create the folder');
        $this->waitForNoInput();
        $this->assertSame(0, (int) Db::pdo()->query("SELECT COUNT(*) FROM folders WHERE name = 'Nope'")->fetchColumn());
    }

    // Starting a second edit (criterion 7)

    public function testNewFolderWhileRenameHasTextCommitsTheRenameFirst(): void
    {
        Folder::create(owner: $this->user, name: 'Old');
        $this->openApp();
        $this->row('Old')->click();
        $this->startToolbarRename();
        $this->page->fill(self::INPUT, 'Renamed');

        $this->clickCreate('folder');

        $this->row('Renamed')->waitFor();
        $this->assertSame('Renamed', Folder::get(name: 'Renamed')->name);
        $this->typeFolderName('Fresh');
        $this->row('Fresh')->waitFor();
        $this->assertSame('Fresh', Folder::get(name: 'Fresh')->name);
    }

    public function testNewFolderWhileRenameUnchangedCancelsTheRename(): void
    {
        Folder::create(owner: $this->user, name: 'Old');
        $this->openApp();
        $this->row('Old')->click();
        $this->startToolbarRename();
        $this->recordWrites();

        $this->clickCreate('folder');

        $this->page->waitForFunction('document.querySelectorAll("#tree .row input").length === 1');
        $this->assertSame(['Old', '<input>'], $this->rowLabels(), 'only the placeholder is being edited');
        $this->assertSame([], $this->writes(), 'the unchanged rename sent nothing');
    }

    public function testSecondRenameCommitsTheFirstEdit(): void
    {
        $alpha = Folder::create(owner: $this->user, name: 'Alpha');
        Folder::create(owner: $this->user, name: 'Beta');
        $this->openApp();
        $this->row('Alpha')->click();
        $this->startToolbarRename();
        $this->page->fill(self::INPUT, 'Alpha2');

        $this->row('Beta')->click();

        $this->row('Alpha2')->waitFor();
        $alpha->refreshFromDb();
        $this->assertSame('Alpha2', $alpha->name);
        $this->row('Beta')->click();
        $this->startToolbarRename();
        $this->assertSame('Beta', $this->inputState()['value']);
        $this->typeFolderName('Beta2');
        $this->row('Beta2')->waitFor();
        $this->assertSame('Beta2', Folder::get(name: 'Beta2')->name);
    }

    // While editing (criterion 6)

    public function testRowIsNotDraggableWhileEditing(): void
    {
        Folder::create(owner: $this->user, name: 'F');
        $this->openApp();
        $this->row('F')->click();
        $this->assertTrue((bool) $this->page->evaluate('() => document.querySelector("#tree .row").draggable'));

        $this->startToolbarRename();

        $this->assertFalse((bool) $this->page->evaluate('() => document.querySelector("#tree .row").draggable'));
    }

    public function testClickAndDoubleClickInInputDoNotSelectOrToggle(): void
    {
        $folder = Folder::create(owner: $this->user, name: 'F');
        Note::create(owner: $this->user, title: 'Inside', folder: $folder);
        $this->openApp();
        $this->row('F')->locator('.label')->click();
        $this->startToolbarRename();

        $this->page->locator(self::INPUT)->click();
        $this->page->locator(self::INPUT)->dblclick();

        $this->assertSame(1, $this->inputCount(), 'the input is still open');
        $this->assertSame(['<input>'], $this->rowLabels(), 'the folder is not toggled');
        $this->assertSame(1, $this->selectedRowCount(), 'the selection is unchanged');
        $this->typeFolderName('Renamed');
        $this->row('Renamed')->waitFor();
    }

    public function testEscapeCancelsEditButKeepsSelection(): void
    {
        Folder::create(owner: $this->user, name: 'F');
        $this->openApp();
        $this->row('F')->click();
        $this->startToolbarRename();

        $this->page->keyboard()->press('Escape');

        $this->waitForNoInput();
        $this->row('F')->waitFor();
        $this->assertTrue($this->isSelected('F'), 'Escape cancels the edit, not the selection');
    }

    public function testKeysInInputDoNotReachTheTreeOrTheMenu(): void
    {
        Folder::create(owner: $this->user, name: 'F');
        $this->openApp();
        $this->row('F')->click();
        $this->startToolbarRename();

        $this->page->keyboard()->press('Shift+F10');
        $this->page->keyboard()->press('ArrowDown');
        $this->page->waitForTimeout(200);

        $this->assertFalse($this->menuOpen(), 'Shift+F10 does not open the tree menu');
        $this->assertTrue($this->inputState()['focused'], 'arrow keys stay in the input');
        $this->typeFolderName('Renamed');
        $this->row('Renamed')->waitFor();
    }

    public function testF2DoesNothing(): void
    {
        Folder::create(owner: $this->user, name: 'F');
        $this->openApp();
        $this->row('F')->click();

        $this->page->keyboard()->press('F2');

        $this->page->waitForTimeout(200);
        $this->assertSame(0, $this->inputCount());
        $this->assertSame([], $this->dialogTypes());
        $this->assertSame(['F'], $this->rowLabels());
    }

    // Re-render (criterion 8)

    public function testRenameInputSurvivesTreeReloadWithTypedText(): void
    {
        Folder::create(owner: $this->user, name: 'Old');
        $this->openApp();
        $this->row('Old')->click();
        $this->startToolbarRename();
        $this->page->fill(self::INPUT, 'Typed');

        $this->emitEvent('tree:reload');

        $this->page->waitForTimeout(200);
        $this->assertSame(1, $this->inputCount());
        $this->assertSame('Typed', $this->inputState()['value']);
        $this->assertTrue($this->inputState()['focused']);
        $this->page->keyboard()->press('Enter');
        $this->row('Typed')->waitFor();
        $this->assertSame('Typed', Folder::get(name: 'Typed')->name);
    }

    public function testCreatePlaceholderSurvivesTreeRenderWithTypedText(): void
    {
        Folder::create(owner: $this->user, name: 'Zed');
        $this->openApp();
        $this->clickCreate('folder');
        $this->page->fill(self::INPUT, 'Kept');

        $this->emitEvent('tree:render');

        $this->page->waitForTimeout(200);
        $this->assertSame(1, $this->inputCount());
        $this->assertSame('Kept', $this->inputState()['value']);
        $this->page->keyboard()->press('Enter');
        $this->row('Kept')->waitFor();
        $this->assertSame('Kept', Folder::get(name: 'Kept')->name);
    }

    public function testTreeReloadDropsEditOfFolderThatNoLongerExistsSilently(): void
    {
        Folder::create(owner: $this->user, name: 'Old');
        $this->openApp();
        $this->row('Old')->click();
        $this->startToolbarRename();
        $this->deleteFolderBehindTheUi('Old');

        $this->emitEvent('tree:reload');

        $this->waitForNoInput();
        $this->assertSame(0, $this->row('Old')->count());
        $this->assertStringNotContainsString('Could not rename', $this->statusText());
    }

    // Narrow layout (criterion 9)

    public function testInputIsUsableAt600PixelsAndRowIsAtLeast40PixelsHigh(): void
    {
        Folder::create(owner: $this->user, name: 'Old');
        $this->page->page->setViewportSize(600, 700);
        $this->openApp();
        if ($this->page->locator('#btn-sidebar')->getAttribute('aria-expanded') !== 'true') {
            $this->page->click('#btn-sidebar');
        }
        $this->page->waitForFunction('document.getElementById("btn-sidebar").getAttribute("aria-expanded") === "true"');
        $this->row('Old')->click();
        $this->assertGreaterThanOrEqual(40, $this->page->evaluate('() => document.querySelector("#tree .row").getBoundingClientRect().height'));

        $this->startToolbarRename();

        $metrics = $this->page->evaluate(
            '() => { const i = document.querySelector("#tree .row input"); const row = i.closest(".row").getBoundingClientRect(); const box = i.getBoundingClientRect(); return { rowHeight: row.height, inputWidth: box.width, inputHeight: box.height, right: box.right, viewport: window.innerWidth }; }'
        );
        $this->assertGreaterThanOrEqual(40, $metrics['rowHeight'], 'row height');
        $this->assertGreaterThanOrEqual(80, $metrics['inputWidth'], 'input width');
        $this->assertGreaterThan(0, $metrics['inputHeight']);
        $this->assertLessThanOrEqual($metrics['viewport'], $metrics['right'], 'input inside the viewport');
        $this->typeFolderName('Renamed');
        $this->row('Renamed')->waitFor();
    }
}
