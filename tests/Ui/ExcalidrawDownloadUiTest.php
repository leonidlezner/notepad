<?php

declare(strict_types=1);

namespace Notebook\Tests\Ui;

/** Download of a drawing as .excalidraw with the unsaved scene, and the main menu (point 7, 8 of the contract, decision 8). */
final class ExcalidrawDownloadUiTest extends ExcalidrawUiTestCase
{
    /** @return array{0: string, 1: string} file name, content (see DownloadUiTest::downloadText) */
    private function downloadText(): array
    {
        $this->page->evaluate('() => { window.__downloads = []; }');
        $this->page->click('#btn-download');
        $this->page->waitForFunction('window.__downloads.length === 1');
        $download = $this->page->evaluate('() => window.__downloads[0]');
        return [$download['name'], $download['text']];
    }

    public function testDownloadWritesCurrentUnsavedSceneAsExcalidrawFile(): void
    {
        $board = Note::create(owner: $this->user, title: 'Board', body: self::RECT_SCENE, type: 'excalidraw');
        $this->openApp();
        $this->openDrawing('Board');
        $this->drawRectangle();

        [$filename, $content] = $this->downloadText();

        $this->assertSame('Board.excalidraw', $filename);
        $scene = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('excalidraw', $scene['type']);
        $this->assertCount(2, $scene['elements'], 'the unsaved rectangle is part of the download');
        $this->assertSame(self::RECT_SCENE, $this->storedBody($board), 'download does not save');
    }

    public function testDownloadFileNameUsesSanitizingAndKeepsExcalidrawExtension(): void
    {
        Note::create(owner: $this->user, title: 'Start', body: self::RECT_SCENE, type: 'excalidraw');
        $this->openApp();
        $this->openDrawing('Start');

        foreach ([
            ['Plan.excalidraw', 'Plan.excalidraw'],
            ['a/b:c', 'abc.excalidraw'],
            ['Dr. Smith', 'Dr. Smith.excalidraw'],
            ['...', 'Untitled.excalidraw'],
        ] as [$title, $expected]) {
            $this->page->fill('#title', $title);
            [$filename] = $this->downloadText();
            $this->assertSame($expected, $filename, "title: $title");
        }
    }

    public function testMainMenuOffersOnlyAllowedItems(): void
    {
        Note::create(owner: $this->user, title: 'Board', body: self::RECT_SCENE, type: 'excalidraw');
        $this->openApp();
        $this->openDrawing('Board');

        $this->page->click(self::ROOT . ' .main-menu-trigger');
        $this->page->waitForSelector(self::ROOT . ' .dropdown-menu');
        $items = $this->page->evaluate(
            '(root) => [...document.querySelectorAll(root + " .dropdown-menu-item")].map((e) => e.textContent.trim())',
            self::ROOT,
        );

        foreach (['Export image', 'Reset the canvas'] as $label) {
            $matches = array_filter($items, static fn (string $item) => str_starts_with($item, $label));
            $this->assertNotEmpty($matches, "menu has no '$label' item; found: " . implode(' | ', $items));
        }
        foreach (['Open', 'Save to disk', 'Live collaboration', 'Excalidraw+'] as $forbidden) {
            $this->assertSame([], array_values(array_filter($items, static fn (string $item) => str_starts_with($item, $forbidden))), $forbidden);
        }
        $this->assertSame(1, $this->elementCount(self::ROOT . '.theme--dark'));
        $this->assertSame(0, $this->elementCount('[data-testid="toolbar-image"]'));
    }
}
