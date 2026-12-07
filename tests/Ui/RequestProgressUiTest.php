<?php

declare(strict_types=1);

namespace Notebook\Tests\Ui;

/**
 * api.js shows a slim bar (#progress) while requests are in flight, but only after a short delay,
 * so fast requests cause no flicker. Slow responses are simulated by wrapping window.fetch.
 */
final class RequestProgressUiTest extends UiTestCase
{
    private const DELAY_FETCH_JS = <<<'JS'
    (ms) => {
      const original = window.fetch.bind(window);
      window.fetch = (input, init) =>
        new Promise((resolve) => setTimeout(resolve, ms)).then(() => original(input, init));
    }
    JS;

    private function progressVisible(): bool
    {
        return (bool) $this->page->evaluate(
            "(() => { const p = document.getElementById('progress'); return !!p && !p.hidden; })()"
        );
    }

    public function testBarAppearsOnSlowRequestAndDisappears(): void
    {
        Note::create(owner: $this->user, title: 'T', body: 'x');
        $this->openApp();
        $this->page->waitForSelector('#tree .row');
        $this->page->evaluate(self::DELAY_FETCH_JS, 1500);
        $this->assertFalse($this->progressVisible());
        $this->row('T')->click();
        $this->page->waitForFunction(
            "(() => { const p = document.getElementById('progress'); return !!p && !p.hidden; })()"
        );
        $this->page->waitForSelector('#editor:not([hidden])');
        $this->page->waitForFunction("document.getElementById('progress').hidden");
        $this->assertFalse($this->progressVisible());
    }

    public function testFastRequestShowsNoBar(): void
    {
        Note::create(owner: $this->user, title: 'T', body: 'x');
        $this->openApp();
        $this->page->waitForSelector('#tree .row');
        $this->page->evaluate(self::DELAY_FETCH_JS, 50);
        $this->page->evaluate(
            "window.__seen = false; new MutationObserver(() => { if (!document.getElementById('progress').hidden) window.__seen = true; })
             .observe(document.getElementById('progress'), { attributes: true });"
        );
        $this->row('T')->click();
        $this->page->waitForSelector('#editor:not([hidden])');
        usleep(600_000);
        $this->assertFalse((bool) $this->page->evaluate('window.__seen'));
    }
}
