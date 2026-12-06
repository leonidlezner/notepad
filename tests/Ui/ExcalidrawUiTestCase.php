<?php

declare(strict_types=1);

namespace Notebook\Tests\Ui;

/**
 * Helpers for the Excalidraw document type (docs/issues/document-types-and-excalidraw.md, Step 2).
 *
 * Excalidraw DOM selectors are guesses for Excalidraw 0.18 (data-testid for tools, `.excalidraw` root,
 * `canvas.interactive`); they are listed in the test report for verification.
 */
abstract class ExcalidrawUiTestCase extends BinUiTestCase
{
    protected const DRAWING = '#document-content .type-content[data-type="excalidraw"]';
    protected const ROOT = self::DRAWING . ' .excalidraw';
    protected const CANVAS = self::ROOT . ' canvas.interactive';
    protected const RECT_TOOL = '[data-testid="toolbar-rectangle"]';

    /** A scene written the way the app stores it: one rectangle with a fixed id. */
    protected const RECT_SCENE = '{"type":"excalidraw","version":2,"source":"test","elements":[{"id":"fixture-rect","type":"rectangle","x":10,"y":10,"width":100,"height":50,"angle":0,"strokeColor":"#1e1e1e","backgroundColor":"transparent","fillStyle":"solid","strokeWidth":2,"strokeStyle":"solid","roughness":1,"opacity":100,"groupIds":[],"frameId":null,"roundness":null,"seed":1,"version":1,"versionNonce":1,"isDeleted":false,"boundElements":null,"updated":1,"link":null,"locked":false}],"appState":{"viewBackgroundColor":"#ffffff","gridSize":null},"files":{}}';

    protected function elementCount(string $selector): int
    {
        return (int) $this->page->evaluate('(sel) => document.querySelectorAll(sel).length', $selector);
    }

    /** True when element $first comes before element $second in the DOM (by id). */
    protected function precedes(string $first, string $second): bool
    {
        return (bool) $this->page->evaluate(
            '([a, b]) => !!(document.getElementById(a).compareDocumentPosition(document.getElementById(b)) & Node.DOCUMENT_POSITION_FOLLOWING)',
            [$first, $second],
        );
    }

    protected function openDrawing(string $title): void
    {
        $this->row($title)->click();
        $this->page->waitForFunction('document.getElementById("title").value === ' . json_encode($title));
        $this->page->waitForSelector(self::CANVAS);
    }

    /** Draws a rectangle with the rectangle tool (shortcut "r") on the canvas; the new element becomes selected. */
    protected function drawRectangle(): void
    {
        $box = $this->page->locator(self::CANVAS)->boundingBox();
        $x = $box['x'] + 300;
        $y = $box['y'] + 250;
        $this->page->locator(self::CANVAS)->click(['position' => ['x' => 300, 'y' => 250]]);
        $this->page->keyboard()->press('r');
        $mouse = $this->page->mouse();
        $mouse->move($x, $y);
        $mouse->down();
        $mouse->move($x + 120, $y + 80, ['steps' => 5]);
        $mouse->up();
    }

    protected function storedBody(\Notebook\Tests\Ui\Note $note): string
    {
        $note->refreshFromDb();
        return $note->body;
    }

    /** @return array<string, mixed> */
    protected function storedScene(\Notebook\Tests\Ui\Note $note): array
    {
        return json_decode($this->storedBody($note), true, 512, JSON_THROW_ON_ERROR);
    }

    /** @return list<string> */
    protected function elementIds(\Notebook\Tests\Ui\Note $note): array
    {
        return array_column($this->storedScene($note)['elements'], 'id');
    }

    protected function saveEnabled(): bool
    {
        return !$this->page->locator('#btn-save')->isDisabled();
    }

    /** Number of resource timing entries for a file under /static/notes/vendor/excalidraw/ (all query strings). */
    protected function excalidrawRequests(string $file): int
    {
        return (int) $this->page->evaluate(
            '(name) => performance.getEntriesByType("resource").filter((e) => e.name.includes("/static/notes/vendor/excalidraw/" + name)).length',
            $file,
        );
    }

    /** Excalidraw has no observable idle signal (lazy chunks, scene debounce); callers assert that nothing changed. */
    protected function settle(): void
    {
        $this->page->waitForTimeout(800);
    }
}
