<?php

declare(strict_types=1);

namespace Notebook\Tests\Ui;

/**
 * A failed open reloads the tree and waits for that reload (document.js openAndWait). Each doc.open call waits only
 * for the reload its own failed open started; a stale call (superseded by a later open) resolves without waiting for
 * anyone's reload.
 *
 * Staging: the tree reload is held until the test releases it. Two unknown notes are opened back to back: A's 404
 * arrives late (stale), B's 404 arrives at once (B fails and starts the held reload).
 */
final class OpenPendingReloadUiTest extends UiTestCase
{
    private const SLOW_ID = '00000000-0000-4000-8000-00000000000a';
    private const FAST_ID = '00000000-0000-4000-8000-00000000000b';
    private const SLOW_MS = 800;
    private const SETTLE_MS = 1500;

    private const STAGE_JS = <<<'JS'
    async ([slowPath, fastPath, slowMs]) => {
      const { doc } = await import('/static/notes/js/document.js');
      const original = window.fetch.bind(window);
      const log = [];
      window.__pendingLog = log;
      let release;
      const held = new Promise((resolve) => { release = resolve; });
      window.__releaseTree = () => release();
      window.fetch = (input, init) => {
        const url = typeof input === 'string' ? input : input.url;
        const path = new URL(url, location.href).pathname;
        if (path === slowPath) {
          return new Promise((resolve) => setTimeout(resolve, slowMs)).then(() => original(input, init));
        }
        if (path === '/api/tree/') {
          log.push('tree-requested');
          return held.then(() => {
            log.push('tree-released');
            return original(input, init);
          });
        }
        return original(input, init);
      };
      const a = doc.open(slowPath.split('/')[3]).then((r) => log.push('A-resolved:' + r.reason));
      const b = doc.open(fastPath.split('/')[3]).then((r) => log.push('B-resolved:' + r.reason));
      window.__bothDone = Promise.all([a, b]).then(() => log.push('both-done'));
      return true;
    }
    JS;

    private function log(): array
    {
        return $this->page->evaluate('() => window.__pendingLog.slice()');
    }

    public function testStaleOpenDoesNotWaitForFailedOpensReload(): void
    {
        $this->openApp();
        $this->page->evaluate(self::STAGE_JS, ['/api/notes/' . self::SLOW_ID . '/', '/api/notes/' . self::FAST_ID . '/', self::SLOW_MS]);

        $this->page->waitForTimeout(self::SETTLE_MS);
        $before = $this->log();
        $this->assertSame(
            ['tree-requested', 'A-resolved:stale'],
            $before,
            'while the tree reload is held, the stale call A must have resolved and B must still wait for its reload'
        );

        $this->page->evaluate('() => window.__releaseTree()');
        $this->page->evaluate('() => window.__bothDone');

        $this->assertSame(
            ['tree-requested', 'A-resolved:stale', 'tree-released', 'B-resolved:missing', 'both-done'],
            $this->log(),
            'B (the failing call) resolves only after its reload was released'
        );
    }
}
