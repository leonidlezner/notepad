<?php

declare(strict_types=1);

namespace Notebook\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Contract of the pure module public/static/notes/js/page-lifecycle.js, which exports createPageLifecycle(ports).
 * The ES module is run with node (skipped when node is missing). The module imports nothing: every side effect goes
 * through the ports below. The model and the selection are the REAL instances (tree-model.js, tree-selection.js);
 * the driver only wraps model.load and selection.restore to log them.
 *
 * Ports (all injected):
 *   api(method, url) -> Promise<{status, ok, data}>        GET /api/tree/ returns {folders, notes}. ok is true for 2xx.
 *   status(message, isError).
 *   confirm(message) -> boolean (synchronous).
 *   bin.load() -> Promise.
 *   model, selection          the real instances: model.load(tree), model.notes(), model.folders(),
 *                             selection.restore({selection, anchor, expanded}), selection.snapshot().
 *   doc {
 *     current() -> {id} | null          (not logged)
 *     open(id, opts) -> Promise<{ok}>   opts = {nav: 'replace' | 'none'}
 *     close()
 *     cancelPending()
 *     confirmDiscard() -> {ok}          ok false when the user keeps the open note
 *     flushDraft()
 *   }
 *   drafts {
 *     ids() -> [id]                     every draft in storage, orphans included
 *     liveIds() -> [id]                 only drafts of notes in the model
 *     remove(id)
 *     removeOrphans()                   drops the drafts of notes that are not in the model
 *   }
 *   view {
 *     read() -> {selection, anchor, note} | null     (the stored view, sessionStorage)
 *     write(view)                       view = {selection, anchor, note}
 *     clear()
 *   }
 *   expanded {
 *     read() -> [id]                    never null (localStorage)
 *     write(ids)                        always called on persist with the snapshot's expanded folders
 *   }
 *   url {
 *     noteId() -> id | null             (not logged) the note id in the path
 *     arrivedAt() -> delta              how far the user moved in history (negative: back)
 *     undoMove(delta)
 *   }
 *
 * Interface and outcome shapes (the implementer follows these):
 *   load() -> Promise<{ok: true} | {ok: false}>.  One method for the first and every later load. Whether a load is the
 *     first one is private state: a failed first load stays "first".
 *   navigate() -> Promise<{action: 'none' | 'refused' | 'closed' | 'opened'}>   (the popstate decision).
 *   leaving() -> {warn: bool}     synchronous (beforeunload).
 *   logout() -> {proceed: bool}   synchronous (logout submit: preventDefault unless proceed).
 *   persist()                     synchronous, returns nothing. A silent no-op until the first load was restored, and
 *                                 after logout() proceeded.
 *
 * Trace: every port call that has an effect or a decision is logged once, in order, as one line:
 *   "api GET /api/tree/"                  api(method, url)
 *   "status[error]: <message>" / "status: <message>"
 *   "confirm: <message>"
 *   "bin.load", "model.load", "selection.restore"
 *   "doc.open:<id>:<nav|->", "doc.close", "doc.cancelPending", "doc.confirmDiscard", "doc.flushDraft"
 *   "drafts.ids", "drafts.liveIds", "drafts.remove:<id>", "drafts.removeOrphans"
 *   "view.read", "view.write", "view.clear", "expanded.read", "expanded.write"
 *   "url.arrivedAt", "url.undoMove:<delta>"
 * Not logged: doc.current, url.noteId, model.notes, model.folders, selection.snapshot (pure queries).
 *
 * Contract decisions (the implementer follows these):
 *   First load, in this order: view.read and expanded.read (before anything is loaded), api GET, bin.load, model.load,
 *     drafts.removeOrphans, selection.restore, then ONE persist (view.write or view.clear, then expanded.write), then
 *     doc.open(id, {nav: 'replace'}) when there is an id to open (see Restore). The first persist runs before the open,
 *     so its note is null; the document:changed trigger of the wiring persists the open note afterwards.
 *   Restore: the URL note id wins over the stored note. A URL note id that the model knows is selected (the selection
 *     is just that note, the anchor is the note). A URL note id that the model does NOT know (a binned note, someone
 *     else's, a bad id) is not selected and does not fall back to the stored note: the stored selection and anchor are
 *     restored as usual, but the URL id is still opened with doc.open(urlId, {nav: 'replace'}) so that doc.open can show
 *     it read-only from the bin or report 'Note not found'. No URL note: a known stored note is selected (the selection
 *     is just that note); an unknown stored note is dropped and the stored selection and anchor are restored. The real
 *     selection drops unknown items and reveals the ancestors of the selected items.
 *   A failed first load: api GET, status 'Could not load notes' (error), {ok: false}, no bin.load, and no restore.
 *     The next load reads the stored view again and is a first load.
 *   Later loads: api GET, bin.load, model.load, drafts.removeOrphans. Nothing else (no view or expanded reads, no
 *     restore, no persist, no doc.open). A failed later GET: api GET, status error, {ok: false}.
 *   persist(): view.write({selection, anchor, note}) with note = doc.current().id or null, or view.clear() when nothing
 *     is selected and no note is open. Then expanded.write(snapshot.expanded).
 *   navigate(): doc.cancelPending, url.arrivedAt, then compare url.noteId() with doc.current().id. Equal: none (nothing
 *     else). Otherwise doc.confirmDiscard: refused -> url.undoMove(delta), refused. No id: doc.close, closed. Else
 *     doc.open(id, {nav: 'none'}), opened.
 *   leaving(): doc.flushDraft, drafts.liveIds, warn = liveIds non-empty. After logout proceeded: nothing at all (no
 *     flush, warn false). The flush after logout would recreate a draft that logout removed; today's beforeunload
 *     returns before the flush once loggingOut is set.
 *   logout(): doc.flushDraft, drafts.ids, drafts.liveIds. Live drafts: confirm with the exact text (count = liveIds),
 *     cancel -> {proceed: false}, nothing else. Then (no live drafts, or OK): drafts.remove for each id from ids() in
 *     that order, view.clear, logging-out state (persist stops, leaving stops), {proceed: true}.
 *   Logout confirm text: "You have <n> unsaved draft(s) in this browser. They will be deleted when you log out.\n\nLog
 *     out anyway?"
 *   Statuses (exact): 'Could not load notes'.
 *
 * Scenario (JSON to the driver stdin):
 *   routes: {"METHOD /url": [response, ...]} consumed in order, the last one repeats. response = {status, data,
 *     defer?: true}. A deferred response waits for a resolve step. Unknown routes answer 599.
 *   view: stored view (null for none). expanded: stored expanded folders (null for none).
 *   url: {noteId, delta}. doc: {current, discardOk}. drafts: [ids]. answers: confirm answers queue (default false).
 *   steps: {call, args, name?} calls a page method (with name the promise is stored); {await: name};
 *     {resolve: index, with?} answers a deferred api request; {sel, args} calls a real selection method (not logged);
 *     {doc: {...}}, {url: {...}}, {drafts: [...]}, {setView: view|null}, {setExpanded: [...]|null} change the fakes;
 *     {answers: [...]} queues confirm answers.
 * Output: {results (one per step), log, state: {view, expanded, drafts, doc, selection (snapshot)}}.
 *
 * Fixtures: folders f1 "Work" (root), f2 "Plans" (in f1), f3 "Archive" (root, empty). Notes n1 "First" (root,
 * markdown), n2 "Second" (in f1, markdown), n3 "Feed" (in f2, feed).
 */
final class PageLifecycleTest extends TestCase
{
    private const MODULE = __DIR__ . '/../public/static/notes/js/page-lifecycle.js';
    private const MODEL = __DIR__ . '/../public/static/notes/js/tree-model.js';
    private const SELECTION = __DIR__ . '/../public/static/notes/js/tree-selection.js';

    /** Trace of a first load that finds nothing stored and no URL note, up to (excluding) the restore. */
    private const HEAD = [
        'view.read',
        'expanded.read',
        'api GET /api/tree/',
        'bin.load',
        'model.load',
        'drafts.removeOrphans',
    ];

    private const LATER = [
        'api GET /api/tree/',
        'bin.load',
        'model.load',
        'drafts.removeOrphans',
    ];

    private const DRIVER = <<<'JS'
    import * as mod from '__MODULE__';
    import { createTreeModel } from '__MODEL__';
    import { createTreeSelection } from '__SELECTION__';
    let input = '';
    process.stdin.setEncoding('utf8');
    process.stdin.on('data', (d) => { input += d; });
    process.stdin.on('end', async () => {
      const scenario = JSON.parse(input);
      const plain = (value) => (value === undefined ? null : JSON.parse(JSON.stringify(value)));
      const flush = async () => { for (let i = 0; i < 10; i++) await new Promise((r) => setImmediate(r)); };
      const SYNC = ['leaving', 'logout', 'persist'];
      const log = [];
      const op = (port, name, ...args) => { log.push({ port, op: name, args: plain(args) }); };
      const requests = [];
      const hits = {};
      const routes = scenario.routes || {};
      const answers = [...(scenario.answers || [])];
      const pending = {};
      const drafts = [...(scenario.drafts || [])];
      const docState = { current: null, discardOk: true, ...(scenario.doc || {}) };
      const urlState = { noteId: null, delta: 0, ...(scenario.url || {}) };
      let storedView = plain(scenario.view);
      let storedExpanded = plain(scenario.expanded);

      const rawModel = createTreeModel();
      const rawSelection = createTreeSelection({
        read: () => ({ folders: rawModel.folders(), notes: rawModel.notes() }),
      });
      const spy = (target, port, methods) => new Proxy(target, {
        get(obj, key) {
          const value = obj[key];
          if (typeof value !== 'function') return value;
          if (!methods.includes(key)) return value.bind(obj);
          return (...args) => {
            op(port, key);
            return value.apply(obj, args);
          };
        },
      });
      const known = (id) => rawModel.notes().some((n) => n.id === id);

      const apiPort = (method, url) => {
        const key = `${method} ${url}`;
        hits[key] = (hits[key] || 0) + 1;
        const list = routes[key] || [];
        const scripted = list.length
          ? list[Math.min(hits[key], list.length) - 1]
          : { status: 599, data: { error: 'no route ' + key } };
        log.push({ port: 'api', method, url });
        const entry = { scripted, resolve: null };
        requests.push(entry);
        const respond = (r) => ({ status: r.status, ok: r.status >= 200 && r.status < 300, data: plain(r.data) });
        if (scripted.defer) return new Promise((resolve) => { entry.resolve = (r) => resolve(respond(r)); });
        return Promise.resolve(respond(scripted));
      };

      const ports = {
        api: apiPort,
        status: (message, isError) => { log.push({ port: 'status', message, isError: !!isError }); },
        confirm: (message) => {
          const answer = answers.length ? !!answers.shift() : false;
          log.push({ port: 'confirm', message });
          return answer;
        },
        bin: { load: async () => { op('bin', 'load'); } },
        model: spy(rawModel, 'model', ['load']),
        selection: spy(rawSelection, 'selection', ['restore']),
        doc: {
          current: () => (docState.current ? { ...docState.current } : null),
          open: async (id, opts) => {
            op('doc', 'open', id, opts?.nav ?? null);
            docState.current = { id };
            return { ok: true };
          },
          close: () => { op('doc', 'close'); docState.current = null; },
          cancelPending: () => { op('doc', 'cancelPending'); },
          confirmDiscard: () => { op('doc', 'confirmDiscard'); return { ok: docState.discardOk }; },
          flushDraft: () => { op('doc', 'flushDraft'); },
        },
        drafts: {
          ids: () => { op('drafts', 'ids'); return [...drafts]; },
          liveIds: () => { op('drafts', 'liveIds'); return drafts.filter((id) => known(id)); },
          remove: (id) => {
            op('drafts', 'remove', id);
            const at = drafts.indexOf(id);
            if (at >= 0) drafts.splice(at, 1);
          },
          removeOrphans: () => {
            op('drafts', 'removeOrphans');
            for (const id of [...drafts]) {
              if (!known(id)) drafts.splice(drafts.indexOf(id), 1);
            }
          },
        },
        view: {
          read: () => { op('view', 'read'); return plain(storedView); },
          write: (view) => { op('view', 'write'); storedView = plain(view); },
          clear: () => { op('view', 'clear'); storedView = null; },
        },
        expanded: {
          read: () => { op('expanded', 'read'); return plain(storedExpanded) || []; },
          write: (ids) => { op('expanded', 'write'); storedExpanded = plain(ids); },
        },
        url: {
          noteId: () => urlState.noteId,
          arrivedAt: () => { op('url', 'arrivedAt'); return urlState.delta; },
          undoMove: (delta) => { op('url', 'undoMove', delta); },
        },
      };

      const page = mod.createPageLifecycle(ports);
      const results = [];
      for (const step of scenario.steps) {
        try {
          if (step.call) {
            const value = page[step.call](...(step.args || []));
            if (SYNC.includes(step.call) && value && typeof value.then === 'function') {
              throw new Error(`${step.call} must be synchronous`);
            }
            if (step.name) {
              pending[step.name] = Promise.resolve(value);
              pending[step.name].catch(() => {});
              results.push(null);
            } else {
              results.push(plain(await value));
            }
          } else if (step.await) {
            results.push(plain(await pending[step.await]));
          } else if (step.resolve !== undefined) {
            const entry = requests[step.resolve];
            entry.resolve({ ...entry.scripted, ...(step.with || {}) });
            await flush();
            results.push(null);
          } else if (step.sel) {
            results.push(plain(rawSelection[step.sel](...(step.args || []))));
          } else if (step.doc) {
            Object.assign(docState, step.doc);
            results.push(null);
          } else if (step.url) {
            Object.assign(urlState, step.url);
            results.push(null);
          } else if (step.drafts) {
            drafts.splice(0, drafts.length, ...step.drafts);
            results.push(null);
          } else if (step.setView !== undefined) {
            storedView = plain(step.setView);
            results.push(null);
          } else if (step.setExpanded !== undefined) {
            storedExpanded = plain(step.setExpanded);
            results.push(null);
          } else if (step.answers) {
            answers.push(...step.answers);
            results.push(null);
          } else {
            results.push({ error: 'unknown step ' + JSON.stringify(step) });
          }
        } catch (error) {
          results.push({ error: String((error && error.message) || error) });
        }
      }

      process.stdout.write(JSON.stringify({
        results,
        log,
        state: {
          view: plain(storedView),
          expanded: plain(storedExpanded),
          drafts: [...drafts],
          doc: docState.current ? { ...docState.current } : null,
          selection: plain(rawSelection.snapshot()),
        },
      }));
    });
    JS;

    private static ?bool $nodeAvailable = null;

    // Scenario builders

    /** @return array{call: string, args: list<mixed>} */
    private static function call(string $method, mixed ...$args): array
    {
        return ['call' => $method, 'args' => $args];
    }

    /** @return array{call: string, args: list<mixed>, name: string} */
    private static function named(string $name, string $method, mixed ...$args): array
    {
        return ['call' => $method, 'args' => $args, 'name' => $name];
    }

    private static function await(string $name): array
    {
        return ['await' => $name];
    }

    private static function resolve(int $index, array $with = []): array
    {
        return ['resolve' => $index, 'with' => (object) $with];
    }

    /** Selection method called directly, not logged (sets up the selection). */
    private static function sel(string $method, mixed ...$args): array
    {
        return ['sel' => $method, 'args' => $args];
    }

    private static function docState(array $fields): array
    {
        return ['doc' => (object) $fields];
    }

    private static function urlState(array $fields): array
    {
        return ['url' => (object) $fields];
    }

    /** @param list<string> $ids */
    private static function drafts(array $ids): array
    {
        return ['drafts' => $ids];
    }

    private static function setView(?array $view): array
    {
        return ['setView' => $view];
    }

    /** @param list<string>|null $ids */
    private static function setExpanded(?array $ids): array
    {
        return ['setExpanded' => $ids];
    }

    private static function answers(bool ...$answers): array
    {
        return ['answers' => $answers];
    }

    // Fixtures

    /** @return list<array{id: string, name: string, parent: ?string}> */
    private static function folders(): array
    {
        return [
            ['id' => 'f1', 'name' => 'Work', 'parent' => null],
            ['id' => 'f2', 'name' => 'Plans', 'parent' => 'f1'],
            ['id' => 'f3', 'name' => 'Archive', 'parent' => null],
        ];
    }

    /** @return list<array{id: string, title: string, folder: ?string, type: string}> */
    private static function notes(): array
    {
        return [
            ['id' => 'n1', 'title' => 'First', 'folder' => null, 'type' => 'markdown'],
            ['id' => 'n2', 'title' => 'Second', 'folder' => 'f1', 'type' => 'markdown'],
            ['id' => 'n3', 'title' => 'Feed', 'folder' => 'f2', 'type' => 'feed'],
        ];
    }

    /** @return array{folders: list<array<string, mixed>>, notes: list<array<string, mixed>>} */
    private static function tree(): array
    {
        return ['folders' => self::folders(), 'notes' => self::notes()];
    }

    private static function ok(array $data = []): array
    {
        return ['status' => 200, 'data' => $data];
    }

    private static function failure(int $status, string $error = 'error'): array
    {
        return ['status' => $status, 'data' => ['error' => $error]];
    }

    private static function deferred(array $response): array
    {
        return $response + ['defer' => true];
    }

    /** @return array<string, list<array<string, mixed>>> */
    private static function fixtureRoutes(): array
    {
        return ['GET /api/tree/' => [self::ok(self::tree())]];
    }

    /** @return array{type: string, id: string} */
    private static function item(string $type, string $id): array
    {
        return ['type' => $type, 'id' => $id];
    }

    private static function view(array $selection, ?array $anchor, ?string $note): array
    {
        return ['selection' => $selection, 'anchor' => $anchor, 'note' => $note];
    }

    private static function logoutPrompt(int $count): string
    {
        return "You have {$count} unsaved draft(s) in this browser. They will be deleted when you log out.\n\nLog out anyway?";
    }

    /**
     * Runs the steps on a fresh module instance. $setup keys: routes (merged over the fixtures), answers, drafts, view,
     * expanded, url, doc.
     *
     * @param list<array<string, mixed>> $steps
     * @param array<string, mixed> $setup
     * @return array{results: list<mixed>, log: list<array<string, mixed>>, state: array<string, mixed>}
     */
    private function scenario(array $steps, array $setup = []): array
    {
        if (!self::nodeAvailable()) {
            self::markTestSkipped('node is not installed');
        }
        $scenario = [
            'routes' => array_merge(self::fixtureRoutes(), $setup['routes'] ?? []),
            'answers' => $setup['answers'] ?? [],
            'drafts' => $setup['drafts'] ?? [],
            'view' => $setup['view'] ?? null,
            'expanded' => $setup['expanded'] ?? null,
            'url' => (object) ($setup['url'] ?? []),
            'doc' => (object) ($setup['doc'] ?? []),
            'steps' => $steps,
        ];
        $code = str_replace(
            ['__MODULE__', '__MODEL__', '__SELECTION__'],
            ['file://' . self::MODULE, 'file://' . self::MODEL, 'file://' . self::SELECTION],
            self::DRIVER,
        );
        $process = proc_open(
            ['node', '--input-type=module', '-e', $code],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        fwrite($pipes[0], json_encode($scenario, JSON_THROW_ON_ERROR));
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);
        self::assertSame(0, $exit, "node failed: $stderr");
        return json_decode((string) $stdout, true, 512, JSON_THROW_ON_ERROR);
    }

    private static function nodeAvailable(): bool
    {
        if (self::$nodeAvailable === null) {
            exec('command -v node 2>/dev/null', $out, $code);
            self::$nodeAvailable = $code === 0;
        }
        return self::$nodeAvailable;
    }

    /** @return list<string> */
    private static function trace(array $out): array
    {
        return array_map(static function (array $entry): string {
            if ($entry['port'] === 'api') {
                return "api {$entry['method']} {$entry['url']}";
            }
            if ($entry['port'] === 'status') {
                return ($entry['isError'] ? 'status[error]: ' : 'status: ') . $entry['message'];
            }
            if ($entry['port'] === 'confirm') {
                return 'confirm: ' . $entry['message'];
            }
            $args = array_map(static fn (mixed $arg): string => (string) ($arg ?? '-'), $entry['args']);
            return implode(':', array_merge(["{$entry['port']}.{$entry['op']}"], $args));
        }, $out['log']);
    }

    // First load

    public function testFirstLoadReadsTheStoredViewBeforeTheGetAndPersistsOnce(): void
    {
        $out = $this->scenario([self::call('load')]);

        self::assertSame(['ok' => true], $out['results'][0]);
        self::assertSame(
            array_merge(self::HEAD, ['selection.restore', 'view.clear', 'expanded.write']),
            self::trace($out),
        );
        self::assertSame([], $out['state']['selection']['selection']);
        self::assertNull($out['state']['doc']);
    }

    public function testFirstLoadRestoresTheStoredSelectionAnchorAndExpandedFolders(): void
    {
        $out = $this->scenario(
            [self::call('load')],
            [
                'view' => self::view([self::item('note', 'n3')], self::item('note', 'n3'), null),
                'expanded' => ['f1'],
            ],
        );

        self::assertSame(['ok' => true], $out['results'][0]);
        self::assertSame(
            array_merge(self::HEAD, ['selection.restore', 'view.write', 'expanded.write']),
            self::trace($out),
        );
        self::assertSame([self::item('note', 'n3')], $out['state']['selection']['selection']);
        self::assertSame(self::item('note', 'n3'), $out['state']['selection']['anchor']);
        // The ancestors of the selected note are revealed: its folder f2 and f2's parent f1.
        $expanded = $out['state']['selection']['expanded'];
        sort($expanded);
        self::assertSame(['f1', 'f2'], $expanded);
    }

    public function testFirstLoadOpensTheStoredNoteAndTheNoteReplacesTheStoredSelection(): void
    {
        $out = $this->scenario(
            [self::call('load')],
            [
                'view' => self::view(
                    [self::item('note', 'n1'), self::item('note', 'n3')],
                    self::item('note', 'n3'),
                    'n2',
                ),
            ],
        );

        self::assertSame(['ok' => true], $out['results'][0]);
        self::assertSame(
            array_merge(self::HEAD, ['selection.restore', 'view.write', 'expanded.write', 'doc.open:n2:replace']),
            self::trace($out),
        );
        self::assertSame([self::item('note', 'n2')], $out['state']['selection']['selection']);
        self::assertSame(['id' => 'n2'], $out['state']['doc']);
        self::assertSame(['f1'], $out['state']['selection']['expanded']);
    }

    public function testUrlNoteWinsOverTheStoredNote(): void
    {
        $out = $this->scenario(
            [self::call('load')],
            [
                'url' => ['noteId' => 'n1'],
                'view' => self::view([self::item('note', 'n3')], self::item('note', 'n3'), 'n2'),
            ],
        );

        self::assertSame(
            array_merge(self::HEAD, ['selection.restore', 'view.write', 'expanded.write', 'doc.open:n1:replace']),
            self::trace($out),
        );
        self::assertSame([self::item('note', 'n1')], $out['state']['selection']['selection']);
        self::assertSame(['id' => 'n1'], $out['state']['doc']);
    }

    public function testUnknownUrlNoteIsOpenedButNeitherSelectedNorReplacedByTheStoredNote(): void
    {
        $out = $this->scenario(
            [self::call('load')],
            [
                'url' => ['noteId' => 'ghost'],
                'view' => self::view([self::item('note', 'n3')], self::item('note', 'n3'), 'n2'),
            ],
        );

        self::assertSame(['ok' => true], $out['results'][0]);
        self::assertSame(array_merge(
            self::HEAD,
            ['selection.restore', 'view.write', 'expanded.write', 'doc.open:ghost:replace'],
        ), self::trace($out));
        // The stored note is neither opened nor selected; the stored selection still applies (as restoreView does today).
        self::assertSame([self::item('note', 'n3')], $out['state']['selection']['selection']);
        self::assertSame(['id' => 'ghost'], $out['state']['doc']);
    }

    public function testUnknownUrlNoteWithoutAStoredViewIsStillOpened(): void
    {
        $out = $this->scenario([self::call('load')], ['url' => ['noteId' => 'ghost']]);

        self::assertSame(['ok' => true], $out['results'][0]);
        self::assertSame(array_merge(
            self::HEAD,
            ['selection.restore', 'view.clear', 'expanded.write', 'doc.open:ghost:replace'],
        ), self::trace($out));
        self::assertSame([], $out['state']['selection']['selection']);
        self::assertSame(['id' => 'ghost'], $out['state']['doc']);
    }

    public function testStoredNoteThatNoLongerExistsIsDropped(): void
    {
        $out = $this->scenario(
            [self::call('load')],
            ['view' => self::view([], null, 'ghost')],
        );

        self::assertSame(
            array_merge(self::HEAD, ['selection.restore', 'view.clear', 'expanded.write']),
            self::trace($out),
        );
        self::assertNull($out['state']['doc']);
        self::assertSame([], $out['state']['selection']['selection']);
    }

    public function testStoredSelectionItemsThatNoLongerExistAreDropped(): void
    {
        $out = $this->scenario(
            [self::call('load')],
            [
                'view' => self::view(
                    [self::item('folder', 'f9'), self::item('note', 'n1')],
                    self::item('folder', 'f9'),
                    null,
                ),
            ],
        );

        self::assertSame(
            array_merge(self::HEAD, ['selection.restore', 'view.write', 'expanded.write']),
            self::trace($out),
        );
        self::assertSame([self::item('note', 'n1')], $out['state']['selection']['selection']);
        self::assertSame(self::item('note', 'n1'), $out['state']['selection']['anchor']);
        self::assertNull($out['state']['doc']);
    }

    public function testUrlNoteOpensWithoutAStoredView(): void
    {
        $out = $this->scenario([self::call('load')], ['url' => ['noteId' => 'n1']]);

        self::assertSame(
            array_merge(self::HEAD, ['selection.restore', 'view.write', 'expanded.write', 'doc.open:n1:replace']),
            self::trace($out),
        );
        self::assertSame([self::item('note', 'n1')], $out['state']['selection']['selection']);
    }

    // Failed and later loads

    public function testFailedFirstLoadShowsTheStatusAndReportsNotOk(): void
    {
        $out = $this->scenario(
            [self::call('load')],
            ['routes' => ['GET /api/tree/' => [self::failure(500)]]],
        );

        self::assertSame(['ok' => false], $out['results'][0]);
        self::assertSame([
            'view.read',
            'expanded.read',
            'api GET /api/tree/',
            'status[error]: Could not load notes',
        ], self::trace($out));
        self::assertNull($out['state']['view']);
    }

    public function testFailedFirstLoadIsRetriedAsAFirstLoad(): void
    {
        $out = $this->scenario(
            [self::call('load'), self::call('load')],
            ['routes' => ['GET /api/tree/' => [self::failure(500), self::ok(self::tree())]]],
        );

        self::assertSame(['ok' => false], $out['results'][0]);
        self::assertSame(['ok' => true], $out['results'][1]);
        self::assertSame(array_merge(
            [
                'view.read',
                'expanded.read',
                'api GET /api/tree/',
                'status[error]: Could not load notes',
            ],
            self::HEAD,
            ['selection.restore', 'view.clear', 'expanded.write'],
        ), self::trace($out));
    }

    public function testLaterLoadOnlyFetchesLoadsTheBinAndTheModel(): void
    {
        $out = $this->scenario(
            [self::call('load'), self::call('load')],
            ['url' => ['noteId' => 'n1']],
        );

        self::assertSame(['ok' => true], $out['results'][1]);
        self::assertSame(array_merge(
            self::HEAD,
            ['selection.restore', 'view.write', 'expanded.write', 'doc.open:n1:replace'],
            self::LATER,
        ), self::trace($out));
        self::assertSame(['id' => 'n1'], $out['state']['doc']);
    }

    public function testLaterLoadAfterAFailedGetKeepsTheRestoredStateAndReportsNotOk(): void
    {
        $out = $this->scenario(
            [self::call('load'), self::call('load')],
            ['routes' => ['GET /api/tree/' => [self::ok(self::tree()), self::failure(500)]]],
        );

        self::assertSame(['ok' => false], $out['results'][1]);
        self::assertSame(array_merge(
            self::HEAD,
            ['selection.restore', 'view.clear', 'expanded.write'],
            ['api GET /api/tree/', 'status[error]: Could not load notes'],
        ), self::trace($out));
    }

    // Persistence

    public function testPersistBeforeTheFirstLoadWritesNothing(): void
    {
        $view = self::view([self::item('note', 'n3')], self::item('note', 'n3'), null);
        $out = $this->scenario([self::call('persist')], ['view' => $view, 'expanded' => ['f1']]);

        self::assertSame([], self::trace($out));
        self::assertSame($view, $out['state']['view']);
        self::assertSame(['f1'], $out['state']['expanded']);
    }

    public function testPersistWhileTheFirstLoadWaitsForTheTreeWritesNothing(): void
    {
        $out = $this->scenario(
            [
                self::named('first', 'load'),
                self::call('persist'),
                self::resolve(0),
                self::await('first'),
            ],
            [
                'routes' => ['GET /api/tree/' => [self::deferred(self::ok(self::tree()))]],
                'view' => self::view([self::item('note', 'n3')], self::item('note', 'n3'), null),
            ],
        );

        self::assertNull($out['results'][1]);
        self::assertSame(['ok' => true], $out['results'][3]);
        self::assertSame(array_merge(
            self::HEAD,
            ['selection.restore', 'view.write', 'expanded.write'],
        ), self::trace($out));
    }

    public function testPersistWritesTheSelectionAndTheOpenNoteAfterTheLoad(): void
    {
        $out = $this->scenario(
            [
                self::call('load'),
                self::sel('selectOnly', 'note', 'n1'),
                self::call('persist'),
            ],
            ['url' => ['noteId' => 'n2']],
        );

        self::assertSame(array_merge(
            self::HEAD,
            ['selection.restore', 'view.write', 'expanded.write', 'doc.open:n2:replace'],
            ['view.write', 'expanded.write'],
        ), self::trace($out));
        self::assertSame([
            'selection' => [self::item('note', 'n1')],
            'anchor' => self::item('note', 'n1'),
            'note' => 'n2',
        ], $out['state']['view']);
        self::assertSame(['f1'], $out['state']['expanded']);
    }

    public function testPersistClearsTheViewWhenNothingIsSelectedAndNoNoteIsOpen(): void
    {
        $out = $this->scenario(
            [
                self::call('load'),
                self::sel('clear'),
                self::call('persist'),
            ],
            [
                'view' => self::view([self::item('note', 'n3')], self::item('note', 'n3'), null),
                'expanded' => ['f1'],
            ],
        );

        self::assertSame(array_merge(
            self::HEAD,
            ['selection.restore', 'view.write', 'expanded.write'],
            ['view.clear', 'expanded.write'],
        ), self::trace($out));
        self::assertNull($out['state']['view']);
        $expanded = $out['state']['expanded'];
        sort($expanded);
        self::assertSame(['f1', 'f2'], $expanded);
    }

    public function testPersistWritesTheExpandedFolders(): void
    {
        $out = $this->scenario([
            self::call('load'),
            self::sel('toggleExpanded', 'f3'),
            self::call('persist'),
        ]);

        self::assertSame(array_merge(
            self::HEAD,
            ['selection.restore', 'view.clear', 'expanded.write'],
            ['view.clear', 'expanded.write'],
        ), self::trace($out));
        self::assertSame(['f3'], $out['state']['expanded']);
    }

    public function testNothingIsWrittenAfterLogoutProceeded(): void
    {
        $out = $this->scenario([
            self::call('load'),
            self::call('logout'),
            self::call('persist'),
        ]);

        self::assertSame(['proceed' => true], $out['results'][1]);
        self::assertSame(array_merge(
            self::HEAD,
            ['selection.restore', 'view.clear', 'expanded.write'],
            ['doc.flushDraft', 'drafts.ids', 'drafts.liveIds', 'view.clear'],
        ), self::trace($out));
    }

    // navigate (popstate)

    public function testNavigateToTheOpenNoteDoesNothingElse(): void
    {
        $out = $this->scenario(
            [self::call('navigate')],
            ['doc' => ['current' => ['id' => 'n1']], 'url' => ['noteId' => 'n1', 'delta' => -1]],
        );

        self::assertSame(['action' => 'none'], $out['results'][0]);
        self::assertSame(['doc.cancelPending', 'url.arrivedAt'], self::trace($out));
        self::assertSame(['id' => 'n1'], $out['state']['doc']);
    }

    public function testNavigateWithNoNoteAndNoOpenDocumentIsNone(): void
    {
        $out = $this->scenario([self::call('navigate')]);

        self::assertSame(['action' => 'none'], $out['results'][0]);
        self::assertSame(['doc.cancelPending', 'url.arrivedAt'], self::trace($out));
    }

    public function testNavigateRefusedByTheDiscardPromptUndoesTheMove(): void
    {
        $out = $this->scenario(
            [self::call('navigate')],
            [
                'doc' => ['current' => ['id' => 'n1'], 'discardOk' => false],
                'url' => ['noteId' => 'n2', 'delta' => -1],
            ],
        );

        self::assertSame(['action' => 'refused'], $out['results'][0]);
        self::assertSame([
            'doc.cancelPending',
            'url.arrivedAt',
            'doc.confirmDiscard',
            'url.undoMove:-1',
        ], self::trace($out));
        self::assertSame(['id' => 'n1'], $out['state']['doc']);
    }

    public function testNavigateBackToNoNoteClosesTheDocument(): void
    {
        $out = $this->scenario(
            [self::call('navigate')],
            ['doc' => ['current' => ['id' => 'n1']], 'url' => ['noteId' => null, 'delta' => -1]],
        );

        self::assertSame(['action' => 'closed'], $out['results'][0]);
        self::assertSame([
            'doc.cancelPending',
            'url.arrivedAt',
            'doc.confirmDiscard',
            'doc.close',
        ], self::trace($out));
        self::assertNull($out['state']['doc']);
    }

    public function testNavigateToAnotherNoteOpensItWithoutAHistoryEntry(): void
    {
        $out = $this->scenario(
            [self::call('navigate')],
            ['doc' => ['current' => ['id' => 'n1']], 'url' => ['noteId' => 'n2', 'delta' => -1]],
        );

        self::assertSame(['action' => 'opened'], $out['results'][0]);
        self::assertSame([
            'doc.cancelPending',
            'url.arrivedAt',
            'doc.confirmDiscard',
            'doc.open:n2:none',
        ], self::trace($out));
        self::assertSame(['id' => 'n2'], $out['state']['doc']);
    }

    public function testNavigateFromNoNoteOpensTheNote(): void
    {
        $out = $this->scenario(
            [self::call('navigate')],
            ['url' => ['noteId' => 'n2', 'delta' => 1]],
        );

        self::assertSame(['action' => 'opened'], $out['results'][0]);
        self::assertSame([
            'doc.cancelPending',
            'url.arrivedAt',
            'doc.confirmDiscard',
            'doc.open:n2:none',
        ], self::trace($out));
    }

    // leaving (beforeunload)

    public function testLeavingFlushesTheDraftAndDoesNotWarnWithoutLiveDrafts(): void
    {
        $out = $this->scenario([
            self::call('load'),
            self::drafts(['ghost']),
            self::call('leaving'),
        ]);

        self::assertSame(['warn' => false], $out['results'][2]);
        self::assertSame(array_merge(
            self::HEAD,
            ['selection.restore', 'view.clear', 'expanded.write'],
            ['doc.flushDraft', 'drafts.liveIds'],
        ), self::trace($out));
    }

    public function testLeavingWarnsWhenLiveDraftsExist(): void
    {
        $out = $this->scenario(
            [self::call('load'), self::call('leaving')],
            ['drafts' => ['n1']],
        );

        self::assertSame(['warn' => true], $out['results'][1]);
        self::assertSame(['n1'], $out['state']['drafts']);
    }

    public function testLeavingDoesNothingOnceLoggingOut(): void
    {
        $out = $this->scenario([
            self::call('load'),
            self::call('logout'),
            self::drafts(['n1']),
            self::call('leaving'),
        ]);

        self::assertSame(['warn' => false], $out['results'][3]);
        self::assertSame(array_merge(
            self::HEAD,
            ['selection.restore', 'view.clear', 'expanded.write'],
            ['doc.flushDraft', 'drafts.ids', 'drafts.liveIds', 'view.clear'],
        ), self::trace($out));
    }

    // logout

    public function testLogoutWithoutLiveDraftsProceedsWithoutAsking(): void
    {
        $out = $this->scenario([
            self::call('load'),
            self::call('logout'),
        ]);

        self::assertSame(['proceed' => true], $out['results'][1]);
        self::assertNotContains('confirm: ' . self::logoutPrompt(0), self::trace($out));
        self::assertSame(array_merge(
            self::HEAD,
            ['selection.restore', 'view.clear', 'expanded.write'],
            ['doc.flushDraft', 'drafts.ids', 'drafts.liveIds', 'view.clear'],
        ), self::trace($out));
    }

    public function testLogoutRemovesOrphanDraftsWithoutAsking(): void
    {
        $out = $this->scenario(
            [self::call('logout')],
            ['drafts' => ['ghost']],
        );

        self::assertSame(['proceed' => true], $out['results'][0]);
        self::assertSame([
            'doc.flushDraft',
            'drafts.ids',
            'drafts.liveIds',
            'drafts.remove:ghost',
            'view.clear',
        ], self::trace($out));
        self::assertSame([], $out['state']['drafts']);
    }

    public function testLogoutCancelledKeepsEverythingAndPersistenceStillWorks(): void
    {
        $out = $this->scenario(
            [self::call('load'), self::call('logout'), self::call('persist')],
            [
                'view' => self::view([self::item('note', 'n3')], self::item('note', 'n3'), null),
                'drafts' => ['n1'],
                'answers' => [false],
            ],
        );

        self::assertSame(['proceed' => false], $out['results'][1]);
        self::assertSame(array_merge(
            self::HEAD,
            ['selection.restore', 'view.write', 'expanded.write'],
            ['doc.flushDraft', 'drafts.ids', 'drafts.liveIds', 'confirm: ' . self::logoutPrompt(1)],
            ['view.write', 'expanded.write'],
        ), self::trace($out));
        self::assertSame(['n1'], $out['state']['drafts']);
        self::assertSame(
            self::view([self::item('note', 'n3')], self::item('note', 'n3'), null),
            $out['state']['view'],
        );
    }

    public function testLogoutOkRemovesEveryDraftClearsTheViewAndStopsPersisting(): void
    {
        $out = $this->scenario(
            [self::call('load'), self::call('logout'), self::call('persist')],
            [
                'view' => self::view([self::item('note', 'n3')], self::item('note', 'n3'), null),
                'drafts' => ['n1', 'n2'],
                'answers' => [true],
            ],
        );

        self::assertSame(['proceed' => true], $out['results'][1]);
        self::assertSame(array_merge(
            self::HEAD,
            ['selection.restore', 'view.write', 'expanded.write'],
            [
                'doc.flushDraft',
                'drafts.ids',
                'drafts.liveIds',
                'confirm: ' . self::logoutPrompt(2),
                'drafts.remove:n1',
                'drafts.remove:n2',
                'view.clear',
            ],
        ), self::trace($out));
        self::assertSame([], $out['state']['drafts']);
        self::assertNull($out['state']['view']);
    }
}
