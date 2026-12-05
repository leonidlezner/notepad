<?php

declare(strict_types=1);

namespace Notebook\Tests\Ui;

use Playwright\Locator\LocatorInterface;

/**
 * Helpers for the trash bin UI (docs/issues/trash-bin.md). Binned rows are created through the
 * PDO fixtures with a deletedAt timestamp; T_OLD is deleted before T_NEW (the bin lists the most
 * recently deleted first).
 */
abstract class BinUiTestCase extends UiTestCase
{
    protected const T_OLD = '2026-01-01 10:00:00.000000';
    protected const T_NEW = '2026-02-01 10:00:00.000000';

    /** True when the element is rendered with a non-empty box. */
    protected const VISIBLE_JS = <<<'JS'
    (sel) => {
      const el = document.querySelector(sel);
      if (!el) return false;
      const r = el.getBoundingClientRect();
      return el.getClientRects().length > 0 && r.width > 0 && r.height > 0;
    }
    JS;

    protected const BANNER_SHOWN = '(() => { const b = document.getElementById("bin-banner"); return !!b && b.getClientRects().length > 0; })()';
    protected const BANNER_HIDDEN = '(() => { const b = document.getElementById("bin-banner"); return !b || b.getClientRects().length === 0; })()';

    protected function visible(string $selector): bool
    {
        return (bool) $this->page->evaluate(self::VISIBLE_JS, $selector);
    }

    protected function binRow(string $label): LocatorInterface
    {
        return $this->page->locator('#bin-list .bin-row')->filter(['hasText' => $label]);
    }

    /** @return list<string> */
    protected function binLabels(): array
    {
        return $this->page->evaluate(
            "() => [...document.querySelectorAll('#bin-list .bin-row .label')].map(e => e.textContent)"
        );
    }

    protected function binCount(): string
    {
        return trim($this->page->locator('#bin-count')->innerText());
    }

    /** The visible text of the toggle with whitespace normalized, e.g. "Bin (5)". */
    protected function binToggleText(): string
    {
        return trim((string) preg_replace('/\s+/', ' ', (string) $this->page->locator('#bin-toggle')->innerText()));
    }

    protected function path(): string
    {
        return (string) parse_url($this->page->url(), PHP_URL_PATH);
    }

    protected function docTitle(): string
    {
        return (string) $this->page->evaluate('() => document.title');
    }

    protected function titleReadOnly(): bool
    {
        return (bool) $this->page->evaluate('() => document.getElementById("title").readOnly');
    }

    protected function editorContentEditable(): ?string
    {
        return $this->page->evaluate('() => document.querySelector("#editor-host .cm-content")?.getAttribute("contenteditable") ?? null');
    }

    protected function openBinNote(string $title): void
    {
        $this->binRow($title)->locator('.label')->click();
        $this->page->waitForFunction('document.getElementById("title").value === ' . json_encode($title));
        $this->page->waitForFunction('!!document.querySelector("#editor-host .cm-line")');
    }

    protected function reloadApp(): void
    {
        $this->page->reload();
        $this->page->waitForSelector('#tree .row, #tree .empty-tree', ['state' => 'attached']);
    }

    protected function storedValue(string $key): ?string
    {
        return $this->page->evaluate('(k) => localStorage.getItem(k)', $key);
    }

    protected function binKey(): string
    {
        return sprintf('notebook:%d:bin', $this->user->id);
    }
}
