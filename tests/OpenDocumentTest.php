<?php

declare(strict_types=1);

namespace Notebook\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Contract of the pure module public/static/notes/js/open-document.js, which exports createOpenDocument(ports).
 * The ES module is run with node (skipped when node is missing). The module imports nothing: every side effect goes
 * through the ports below, which the driver fakes from a scenario.
 *
 * Ports (all injected):
 *   api(method, url, data) -> Promise<{status, ok, data}>        ok is true for 2xx.
 *   drafts { read(id) -> draft|null, write(id, draft), remove(id) }   draft = {title, body, base, savedAt}.
 *   confirm(message) -> boolean (synchronous).
 *   status(message, isError).
 *   label(type) -> string        the label of a type, used in "Could not open this <label>".
 *   editor {
 *     prepare(type) -> Promise<record|null>   null: unknown type or not loadable (the editor adapter shows its own status).
 *     mount(record, body) -> canonical body   switches to the record and loads the body; resizes the editor.
 *                                             Throws and changes nothing when the type module cannot load the body.
 *     title(), setTitle(value), content() (canonical), setReadOnly(bool), show(bool)
 *   }
 *   schedule(fn, ms) -> handle, cancel(handle), now() -> epoch ms   (the 300 ms autosave and draft savedAt).
 *   onChange(change)  synchronous; change = {kind, id, nav, binned, reason} (fields absent when not relevant).
 *
 * Contract decisions (the implementer follows these):
 *   Outcomes. open/openBinned: {ok: true} or {ok: false, reason: 'stale'|'missing'|'failed'|'type'}.
 *     save: {ok: true} or {ok: false, reason: 'none'|'clean'|'saving'|'conflict'|'failed'|'stale'}.
 *     confirmDiscard: {ok: true} or {ok: false, reason: 'cancelled'}. edited: {ok: true} or {ok: false, reason: 'none'}.
 *     close, cancelPending, flushDraft: {ok: true}.
 *   Queries: current() -> {id, type, binned, savedTitle} or null; isDirty(); isSaving().
 *   Statuses (exact texts): 'Note not found' (404 live and binned), 'Could not open the note' (other failure),
 *     'Could not restore the unsaved draft', `Could not open this ${label(type)}` (type cannot load, no request
 *     changes), 'Save failed', 'Not saved: the note changed on the server', 'Saved' (isError false).
 *   prepare() returning null: the module returns reason 'type' and adds no status of its own.
 *   Confirm texts: draft prompt starts with "A newer unsaved version of this note was found in this browser (edited "
 *     and ends with "\n\nOK: restore it\nCancel: use the saved version"; discard and conflict texts are exact.
 *   onChange kinds (read the state through the queries; the payload does not carry dirty or saving):
 *     'opened' {id, nav (default 'push'), binned}   once per successful open, after the state is set.
 *     'closed' {id}                                  once per close of an open document.
 *     'dirty'                                        only when isDirty() flips relative to the last reported value.
 *                                                    On open the flip is reported before 'opened'; on close before 'closed'.
 *     'saving'                                       when a PUT starts and when it finishes (isSaving() tells which).
 *     'saved'                                        after a successful PUT of the still-open document.
 *     'failed' {id, reason}                          a failed open ('missing', 'failed', 'type') or a failed save
 *                                                    ('failed', or 'conflict' when the user keeps editing).
 *     Save order on success: 'saving' (end), 'dirty' (if it flipped), 'saved'.
 *     A 409 whose confirm is OK is not reported as failed: the forced retry starts its own 'saving'.
 *     A stale open or save reports nothing except the 'saving' end of a finished save.
 *   Stale: a request whose number is superseded by a newer open, close() or cancelPending() returns reason 'stale'.
 *     An open of the already open live note takes a number too, so it supersedes an in-flight open.
 *   Opening while dirty does not prompt (callers use confirmDiscard first).
 *   Mount rules: a successful mount is followed by a second mount with the draft body when the draft differs.
 *
 * Scenario (JSON to the driver stdin):
 *   clock: epoch ms of the fake clock.
 *   routes: { "METHOD /url": [response, ...] } consumed in order, the last one repeats. response = {status, data,
 *     defer?: true}. A deferred response is held until a resolve step. Unknown routes answer 599.
 *   drafts: { id: draft } initial fake drafts store.
 *   answers: confirm answers queued before the steps.
 *   editor: { brokenBodies: [body], brokenTypes: [type], unknownTypes: [type] } fake editor configuration.
 *   steps: list, each one of
 *     {call, args, name?}   calls a module method. With name, the promise is stored (for await); the result is null.
 *     {await: name}         awaits a stored promise.
 *     {resolve: index, with?} answers the deferred request with that index in the request log.
 *     {advance: ms}         runs the fake timers due up to clock + ms, in order, then sets the clock.
 *     {userEdit: {title?, content?}}  types into the fake editor, then calls edited().
 *     {answers: [...]}      queues more confirm answers.
 * Output: {results (one per step), changes (every onChange payload), state: {current, dirty, saving,
 *   editor: {title, content, readOnly, shown, mounted}, drafts, draftOps, confirms, statuses, requests, timers}}.
 *
 * Fixtures: n1 "First" (markdown, body "alpha body", updated 2026-06-01T10:00Z), n2 "Second" (body "beta body",
 * updated 2026-06-01T11:00Z), n3 "Feed" (type feed), n4 (type unknown), b1 "Gone" (binned, read-only), ghost (404).
 * The fake editor canonicalises a body with CRLF to LF and a trailing newline: "alpha body" is "alpha body\n".
 */
final class OpenDocumentTest extends TestCase
{
    private const MODULE = __DIR__ . '/../public/static/notes/js/open-document.js';

    private const CLOCK = 1780000000000;
    private const N1_UPDATED = '2026-06-01T10:00:00Z';

    private const DRIVER = <<<'JS'
    import * as mod from '__MODULE__';
    let input = '';
    process.stdin.setEncoding('utf8');
    process.stdin.on('data', (d) => { input += d; });
    process.stdin.on('end', async () => {
      const scenario = JSON.parse(input);
      const plain = (value) => (value === undefined ? null : JSON.parse(JSON.stringify(value)));
      const canon = (body) => body.replace(/\r\n/g, '\n').replace(/\s+$/, '') + '\n';
      const labels = { markdown: 'note', excalidraw: 'drawing', feed: 'feed' };
      const flush = async () => { for (let i = 0; i < 5; i++) await new Promise((r) => setImmediate(r)); };

      let clock = scenario.clock;
      let nextTimer = 1;
      let timers = [];
      const changes = [];
      const requests = [];
      const routes = scenario.routes || {};
      const hits = {};
      const answers = [...(scenario.answers || [])];
      const confirms = [];
      const statuses = [];
      const draftOps = [];
      const drafts = plain(scenario.drafts || {});
      const config = scenario.editor || {};
      const editor = { title: '', raw: '', readOnly: false, shown: false, mounted: null };
      const records = {};
      const pending = {};

      const apiPort = (method, url, data) => {
        const key = `${method} ${url}`;
        hits[key] = (hits[key] || 0) + 1;
        const list = routes[key] || [];
        const scripted = list.length
          ? list[Math.min(hits[key], list.length) - 1]
          : { status: 599, data: { error: 'no route ' + key } };
        const entry = { method, url, data: plain(data), scripted, resolve: null };
        requests.push(entry);
        const respond = (r) => ({ status: r.status, ok: r.status >= 200 && r.status < 300, data: plain(r.data) });
        if (scripted.defer) return new Promise((resolve) => { entry.resolve = (r) => resolve(respond(r)); });
        return Promise.resolve(respond(scripted));
      };

      const editorPort = {
        prepare: async (type) => {
          if ((config.unknownTypes || []).includes(type)) return null;
          records[type] = records[type] || { type };
          return records[type];
        },
        mount: (record, body) => {
          if ((config.brokenTypes || []).includes(record.type)) throw new Error('cannot load ' + record.type);
          if ((config.brokenBodies || []).includes(body)) throw new Error('cannot load body');
          editor.raw = canon(body);
          editor.mounted = record.type;
          return canon(body);
        },
        title: () => editor.title,
        setTitle: (value) => { editor.title = value; },
        content: () => (editor.mounted ? canon(editor.raw) : ''),
        setReadOnly: (value) => { editor.readOnly = !!value; },
        show: (value) => { editor.shown = !!value; },
      };

      const draftsPort = {
        read: (id) => (drafts[id] === undefined ? null : plain(drafts[id])),
        write: (id, draft) => { drafts[id] = plain(draft); draftOps.push({ op: 'write', id }); },
        remove: (id) => { delete drafts[id]; draftOps.push({ op: 'remove', id }); },
      };

      const advance = (ms) => {
        const target = clock + ms;
        for (;;) {
          const due = timers.filter((t) => t.due <= target).sort((a, b) => a.due - b.due || a.id - b.id)[0];
          if (!due) break;
          timers = timers.filter((t) => t !== due);
          clock = due.due;
          due.fn();
        }
        clock = target;
      };

      const ports = {
        api: apiPort,
        drafts: draftsPort,
        confirm: (message) => { confirms.push(message); return answers.length ? !!answers.shift() : false; },
        status: (message, isError) => { statuses.push({ message, isError: !!isError }); },
        label: (type) => labels[type] || 'document',
        editor: editorPort,
        schedule: (fn, ms) => { const t = { id: nextTimer++, due: clock + ms, fn }; timers.push(t); return t.id; },
        cancel: (id) => { timers = timers.filter((t) => t.id !== id); },
        now: () => clock,
        onChange: (change) => { changes.push(plain(change)); },
      };

      const doc = mod.createOpenDocument(ports);
      const results = [];
      for (const step of scenario.steps) {
        try {
          if (step.call) {
            const value = doc[step.call](...(step.args || []));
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
          } else if (step.advance !== undefined) {
            advance(step.advance);
            results.push(null);
          } else if (step.userEdit) {
            if ('title' in step.userEdit) editor.title = step.userEdit.title;
            if ('content' in step.userEdit) editor.raw = step.userEdit.content;
            results.push(plain(doc.edited()));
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
        changes,
        state: {
          current: plain(doc.current()),
          dirty: doc.isDirty(),
          saving: doc.isSaving(),
          editor: {
            title: editor.title,
            content: editor.mounted ? canon(editor.raw) : null,
            readOnly: editor.readOnly,
            shown: editor.shown,
            mounted: editor.mounted,
          },
          drafts,
          draftOps,
          confirms,
          statuses,
          requests: requests.map((r) => ({ method: r.method, url: r.url, data: r.data })),
          timers: timers.length,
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

    private static function advance(int $ms): array
    {
        return ['advance' => $ms];
    }

    /** @param array{title?: string, content?: string} $fields */
    private static function edit(array $fields): array
    {
        return ['userEdit' => (object) $fields];
    }

    private static function answers(bool ...$answers): array
    {
        return ['answers' => $answers];
    }

    private static function ok(array $data): array
    {
        return ['status' => 200, 'data' => $data];
    }

    private static function failResponse(int $status, string $error = 'error'): array
    {
        return ['status' => $status, 'data' => ['error' => $error]];
    }

    private static function deferred(array $response): array
    {
        return $response + ['defer' => true];
    }

    private static function note(
        string $id,
        string $title,
        string $body,
        string $updated,
        string $type = 'markdown',
        ?string $deleted = null,
    ): array {
        return [
            'id' => $id,
            'title' => $title,
            'body' => $body,
            'type' => $type,
            'folder' => null,
            'updated_at' => $updated,
            'deleted_at' => $deleted,
        ];
    }

    private static function draft(string $title, string $body, string $base, int $savedAt): array
    {
        return ['title' => $title, 'body' => $body, 'base' => $base, 'savedAt' => $savedAt];
    }

    private static function ms(string $iso): int
    {
        return strtotime($iso) * 1000;
    }

    /** @return array<string, list<array<string, mixed>>> */
    private static function fixtureRoutes(): array
    {
        return [
            'GET /api/notes/n1/' => [self::ok(self::note('n1', 'First', 'alpha body', self::N1_UPDATED))],
            'GET /api/notes/n2/' => [self::ok(self::note('n2', 'Second', 'beta body', '2026-06-01T11:00:00Z'))],
            'GET /api/notes/n3/' => [self::ok(self::note('n3', 'Feed', 'feed body', '2026-06-01T12:00:00Z', 'feed'))],
            'GET /api/notes/n4/' => [self::ok(self::note('n4', 'Mystery', 'mystery body', '2026-06-01T13:00:00Z', 'unknown'))],
            'GET /api/notes/b1/' => [self::failResponse(404, 'Not found')],
            'GET /api/bin/notes/b1/' => [self::ok(self::note(
                'b1',
                'Gone',
                'old body',
                '2026-05-30T09:00:00Z',
                'markdown',
                '2026-06-02T09:00:00Z',
            ))],
            'GET /api/notes/ghost/' => [self::failResponse(404, 'Not found')],
            'GET /api/bin/notes/ghost/' => [self::failResponse(404, 'Not found')],
        ];
    }

    /**
     * Runs the steps on a fresh module instance. $setup keys: clock, routes (merged over the fixtures), drafts,
     * answers, editor.
     *
     * @param list<array<string, mixed>> $steps
     * @param array<string, mixed> $setup
     * @return array{results: list<mixed>, changes: list<array<string, mixed>>, state: array<string, mixed>}
     */
    private function scenario(array $steps, array $setup = []): array
    {
        if (!self::nodeAvailable()) {
            self::markTestSkipped('node is not installed');
        }
        $scenario = [
            'clock' => $setup['clock'] ?? self::CLOCK,
            'routes' => array_merge(self::fixtureRoutes(), $setup['routes'] ?? []),
            'drafts' => (object) ($setup['drafts'] ?? []),
            'answers' => $setup['answers'] ?? [],
            'editor' => (object) ($setup['editor'] ?? []),
            'steps' => $steps,
        ];
        $code = str_replace('__MODULE__', 'file://' . self::MODULE, self::DRIVER);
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
    private static function kinds(array $out): array
    {
        return array_column($out['changes'], 'kind');
    }

    private const SAVED_NOTE_CONFLICT = 'This note was changed on the server (another tab or device) after you opened it.'
        . "\n\nOK: overwrite the server version with yours\nCancel: keep editing without saving";

    private const DISCARD_PROMPT = 'The note "First" has unsaved changes. They will be lost, including the autosaved copy'
        . " in this browser.\n\nContinue without saving?";

    private const DRAFT_PROMPT_START = 'A newer unsaved version of this note was found in this browser (edited ';

    private const DRAFT_PROMPT_END = "\n\nOK: restore it\nCancel: use the saved version";

    // Open

    public function testOpenLoadsTitleCanonicalBodyAndSetsCurrent(): void
    {
        $out = $this->scenario([
            self::call('open', 'n1'),
            self::call('current'),
        ]);
        self::assertSame(['ok' => true], $out['results'][0]);
        self::assertEquals(['id' => 'n1', 'type' => 'markdown', 'binned' => false, 'savedTitle' => 'First'], $out['results'][1]);
        self::assertSame(
            ['title' => 'First', 'content' => "alpha body\n", 'readOnly' => false, 'shown' => true, 'mounted' => 'markdown'],
            $out['state']['editor'],
        );
        self::assertFalse($out['state']['dirty']);
        self::assertSame(['opened'], self::kinds($out));
        self::assertEquals(['id' => 'n1', 'nav' => 'push', 'binned' => false], array_diff_key($out['changes'][0], ['kind' => 1]));
        self::assertSame([['method' => 'GET', 'url' => '/api/notes/n1/', 'data' => null]], $out['state']['requests']);
    }

    public function testOpenPassesNavToOnChange(): void
    {
        $out = $this->scenario([self::call('open', 'n1', ['nav' => 'replace'])]);
        self::assertSame('replace', $out['changes'][0]['nav']);
    }

    public function testOpenAlreadyOpenLiveNoteSendsNoRequest(): void
    {
        $out = $this->scenario([
            self::call('open', 'n1'),
            self::call('open', 'n1'),
        ]);
        self::assertSame(['ok' => true], $out['results'][1]);
        self::assertCount(1, $out['state']['requests']);
        self::assertSame(['opened'], self::kinds($out));
    }

    public function testOpenOfAlreadyOpenNoteSupersedesAnInFlightOpen(): void
    {
        $out = $this->scenario([
            self::call('open', 'n1'),
            self::named('a', 'open', 'n2'),
            self::call('open', 'n1'),
            self::resolve(1),
            self::await('a'),
            self::call('current'),
        ], ['routes' => ['GET /api/notes/n2/' => [self::deferred(self::ok(self::note('n2', 'Second', 'beta body', '2026-06-01T11:00:00Z')))]]]);
        self::assertSame(['ok' => true], $out['results'][2]);
        self::assertSame(['ok' => false, 'reason' => 'stale'], $out['results'][4]);
        self::assertSame('n1', $out['results'][5]['id']);
        self::assertSame(['opened'], self::kinds($out));
    }

    public function testReverseOrderAnswersDropTheStaleOpen(): void
    {
        $out = $this->scenario([
            self::named('a', 'open', 'n1'),
            self::named('b', 'open', 'n2'),
            self::resolve(1),
            self::await('b'),
            self::resolve(0),
            self::await('a'),
            self::call('current'),
        ], ['routes' => [
            'GET /api/notes/n1/' => [self::deferred(self::ok(self::note('n1', 'First', 'alpha body', self::N1_UPDATED)))],
            'GET /api/notes/n2/' => [self::deferred(self::ok(self::note('n2', 'Second', 'beta body', '2026-06-01T11:00:00Z')))],
        ]]);
        self::assertSame(['ok' => true], $out['results'][3]);
        self::assertSame(['ok' => false, 'reason' => 'stale'], $out['results'][5]);
        self::assertSame('n2', $out['results'][6]['id']);
        self::assertSame('Second', $out['state']['editor']['title']);
        self::assertSame(['opened'], self::kinds($out));
        self::assertSame('n2', $out['changes'][0]['id']);
    }

    public function testCloseDuringOpenDropsTheAnswer(): void
    {
        $out = $this->scenario([
            self::named('a', 'open', 'n1'),
            self::call('close'),
            self::resolve(0),
            self::await('a'),
            self::call('current'),
        ], ['routes' => ['GET /api/notes/n1/' => [self::deferred(self::ok(self::note('n1', 'First', 'alpha body', self::N1_UPDATED)))]]]);
        self::assertSame(['ok' => false, 'reason' => 'stale'], $out['results'][3]);
        self::assertNull($out['results'][4]);
        self::assertNull($out['state']['current']);
        self::assertSame([], $out['changes']);
    }

    public function testCancelPendingDropsTheOpenButKeepsCurrent(): void
    {
        $out = $this->scenario([
            self::call('open', 'n2'),
            self::named('a', 'open', 'n1'),
            self::call('cancelPending'),
            self::resolve(1),
            self::await('a'),
            self::call('current'),
        ], ['routes' => ['GET /api/notes/n1/' => [self::deferred(self::ok(self::note('n1', 'First', 'alpha body', self::N1_UPDATED)))]]]);
        self::assertSame(['ok' => true], $out['results'][2]);
        self::assertSame(['ok' => false, 'reason' => 'stale'], $out['results'][4]);
        self::assertSame('n2', $out['results'][5]['id']);
        self::assertSame(['opened'], self::kinds($out));
    }

    // Draft decision

    public function testNoDraftShowsSavedVersionWithoutPrompt(): void
    {
        $out = $this->scenario([self::call('open', 'n1')]);
        self::assertSame([], $out['state']['confirms']);
        self::assertSame([], $out['state']['draftOps']);
        self::assertSame('First', $out['state']['editor']['title']);
    }

    public function testDraftSameAsSavedIsRemovedWithoutPrompt(): void
    {
        $out = $this->scenario(
            [self::call('open', 'n1')],
            ['drafts' => ['n1' => self::draft('First', 'alpha body', self::N1_UPDATED, self::CLOCK)]],
        );
        self::assertSame([], $out['state']['confirms']);
        self::assertArrayNotHasKey('n1', $out['state']['drafts']);
        self::assertSame(['ok' => true], $out['results'][0]);
    }

    public function testOlderDraftIsRemovedWithoutPrompt(): void
    {
        $out = $this->scenario(
            [self::call('open', 'n1')],
            ['drafts' => ['n1' => self::draft('Older', 'older body', '2026-05-01T00:00:00Z', self::ms('2026-05-02T00:00:00Z'))]],
        );
        self::assertSame([], $out['state']['confirms']);
        self::assertArrayNotHasKey('n1', $out['state']['drafts']);
        self::assertSame('First', $out['state']['editor']['title']);
        self::assertFalse($out['state']['dirty']);
    }

    public function testNewerDifferentDraftPromptsAndRestoresOnOk(): void
    {
        $out = $this->scenario(
            [self::call('open', 'n1'), self::call('isDirty')],
            [
                'drafts' => ['n1' => self::draft('Draft', 'draft body', '2026-05-20T00:00:00Z', self::ms('2026-06-02T00:00:00Z'))],
                'answers' => [true],
            ],
        );
        self::assertSame(['ok' => true], $out['results'][0]);
        self::assertCount(1, $out['state']['confirms']);
        self::assertStringStartsWith(self::DRAFT_PROMPT_START, $out['state']['confirms'][0]);
        self::assertStringEndsWith(self::DRAFT_PROMPT_END, $out['state']['confirms'][0]);
        self::assertSame('Draft', $out['state']['editor']['title']);
        self::assertSame("draft body\n", $out['state']['editor']['content']);
        self::assertTrue($out['results'][1]);
        self::assertArrayHasKey('n1', $out['state']['drafts'], 'the restored draft stays until it is saved or discarded');
        self::assertSame('First', $out['state']['current']['savedTitle']);
        self::assertSame(['dirty', 'opened'], self::kinds($out));
    }

    public function testNewerDraftCancelUsesSavedVersionAndRemovesDraft(): void
    {
        $out = $this->scenario(
            [self::call('open', 'n1')],
            [
                'drafts' => ['n1' => self::draft('Draft', 'draft body', '2026-05-20T00:00:00Z', self::ms('2026-06-02T00:00:00Z'))],
                'answers' => [false],
            ],
        );
        self::assertCount(1, $out['state']['confirms']);
        self::assertSame('First', $out['state']['editor']['title']);
        self::assertFalse($out['state']['dirty']);
        self::assertArrayNotHasKey('n1', $out['state']['drafts']);
        self::assertSame(['opened'], self::kinds($out));
    }

    public function testDraftWithEqualBaseIsOfferedEvenWhenSavedAtIsOlder(): void
    {
        $out = $this->scenario(
            [self::call('open', 'n1')],
            [
                'drafts' => ['n1' => self::draft('Draft', 'draft body', self::N1_UPDATED, self::ms('2026-05-01T00:00:00Z'))],
                'answers' => [true],
            ],
        );
        self::assertCount(1, $out['state']['confirms']);
        self::assertSame('Draft', $out['state']['editor']['title']);
    }

    public function testDraftBodyThatCannotLoadIsRemovedAndSavedVersionShown(): void
    {
        $out = $this->scenario(
            [self::call('open', 'n1'), self::call('isDirty')],
            [
                'drafts' => ['n1' => self::draft('Draft', 'draft body', '2026-05-20T00:00:00Z', self::ms('2026-06-02T00:00:00Z'))],
                'answers' => [true],
                'editor' => ['brokenBodies' => ['draft body']],
            ],
        );
        self::assertSame(['ok' => true], $out['results'][0]);
        self::assertSame([['message' => 'Could not restore the unsaved draft', 'isError' => true]], $out['state']['statuses']);
        self::assertArrayNotHasKey('n1', $out['state']['drafts']);
        self::assertSame(['title' => 'First', 'content' => "alpha body\n", 'readOnly' => false, 'shown' => true, 'mounted' => 'markdown'], $out['state']['editor']);
        self::assertFalse($out['results'][1]);
        self::assertSame(['opened'], self::kinds($out));
    }

    // Type module and fallbacks

    public function testTypeModuleThatCannotLoadLeavesEverythingAsItWas(): void
    {
        $out = $this->scenario(
            [
                self::call('open', 'n1'),
                self::call('open', 'n3'),
                self::call('current'),
            ],
            ['editor' => ['brokenTypes' => ['feed']]],
        );
        self::assertSame(['ok' => false, 'reason' => 'type'], $out['results'][1]);
        self::assertSame('n1', $out['results'][2]['id']);
        self::assertSame(['title' => 'First', 'content' => "alpha body\n", 'readOnly' => false, 'shown' => true, 'mounted' => 'markdown'], $out['state']['editor']);
        self::assertSame([['message' => 'Could not open this feed', 'isError' => true]], $out['state']['statuses']);
        self::assertSame(['opened', 'failed'], self::kinds($out));
        self::assertSame('type', $out['changes'][1]['reason']);
    }

    public function testUnknownTypeIsATypeFailureWithoutOwnStatus(): void
    {
        $out = $this->scenario(
            [self::call('open', 'n4')],
            ['editor' => ['unknownTypes' => ['unknown']]],
        );
        self::assertSame(['ok' => false, 'reason' => 'type'], $out['results'][0]);
        self::assertSame([], $out['state']['statuses']);
        self::assertNull($out['state']['current']);
        self::assertSame(['failed'], self::kinds($out));
    }

    public function testLiveNotFoundFallsBackToBinnedNoteReadOnly(): void
    {
        $out = $this->scenario([
            self::call('open', 'b1'),
            self::call('current'),
        ]);
        self::assertSame(['ok' => true], $out['results'][0]);
        self::assertEquals(['id' => 'b1', 'type' => 'markdown', 'binned' => true, 'savedTitle' => 'Gone'], $out['results'][1]);
        self::assertTrue($out['state']['editor']['readOnly']);
        self::assertSame('Gone', $out['state']['editor']['title']);
        self::assertSame(
            ['GET /api/notes/b1/', 'GET /api/bin/notes/b1/'],
            array_map(static fn (array $r): string => $r['method'] . ' ' . $r['url'], $out['state']['requests']),
        );
        self::assertSame([], $out['state']['statuses']);
        self::assertSame(['opened'], self::kinds($out));
        self::assertTrue($out['changes'][0]['binned']);
    }

    public function testBinnedOpenIsReadOnlyAndSecondOpenIsNoOp(): void
    {
        $out = $this->scenario([
            self::call('openBinned', 'b1', ['nav' => 'push']),
            self::call('openBinned', 'b1', ['nav' => 'push']),
            self::call('current'),
        ]);
        self::assertSame(['ok' => true], $out['results'][0]);
        self::assertSame(['ok' => true], $out['results'][1]);
        self::assertTrue($out['results'][2]['binned']);
        self::assertTrue($out['state']['editor']['readOnly']);
        self::assertCount(1, $out['state']['requests']);
        self::assertSame(['opened'], self::kinds($out));
    }

    public function testLiveNoteAfterBinnedIsEditableAgain(): void
    {
        $out = $this->scenario([
            self::call('openBinned', 'b1'),
            self::call('open', 'n1'),
        ]);
        self::assertFalse($out['state']['editor']['readOnly']);
        self::assertFalse($out['state']['current']['binned']);
    }

    public function testNotFoundEverywhereReportsMissingNote(): void
    {
        $out = $this->scenario([self::call('open', 'ghost')]);
        self::assertSame(['ok' => false, 'reason' => 'missing'], $out['results'][0]);
        self::assertSame([['message' => 'Note not found', 'isError' => true]], $out['state']['statuses']);
        self::assertSame(['failed'], self::kinds($out));
        self::assertSame('missing', $out['changes'][0]['reason']);
    }

    public function testOtherApiFailureReportsFailedOpen(): void
    {
        $out = $this->scenario(
            [self::call('open', 'n2')],
            ['routes' => ['GET /api/notes/n2/' => [self::failResponse(500, 'boom')]]],
        );
        self::assertSame(['ok' => false, 'reason' => 'failed'], $out['results'][0]);
        self::assertSame([['message' => 'Could not open the note', 'isError' => true]], $out['state']['statuses']);
        self::assertSame(['failed'], self::kinds($out));
        self::assertSame('failed', $out['changes'][0]['reason']);
        self::assertCount(1, $out['state']['requests'], 'a failure other than 404 does not try the bin');
    }

    public function testFailedOpenFlushesCurrentDraftFirst(): void
    {
        $out = $this->scenario([
            self::call('open', 'n1'),
            self::edit(['title' => 'Edited']),
            self::call('open', 'n2'),
            self::call('current'),
        ], ['routes' => ['GET /api/notes/n2/' => [self::failResponse(500)]]]);
        self::assertSame('n1', $out['results'][3]['id']);
        self::assertEquals(
            ['title' => 'Edited', 'body' => "alpha body\n", 'base' => self::N1_UPDATED, 'savedAt' => self::CLOCK],
            $out['state']['drafts']['n1'],
        );
    }

    // Close

    public function testCloseClearsEditorAndCurrent(): void
    {
        $out = $this->scenario([
            self::call('open', 'n1'),
            self::call('close'),
            self::call('current'),
        ]);
        self::assertSame(['ok' => true], $out['results'][1]);
        self::assertNull($out['results'][2]);
        self::assertFalse($out['state']['editor']['shown']);
        self::assertFalse($out['state']['editor']['readOnly']);
        self::assertFalse($out['state']['dirty']);
        self::assertSame(['opened', 'closed'], self::kinds($out));
        self::assertSame('n1', $out['changes'][1]['id']);
    }

    public function testCloseWithNothingOpenIsSilent(): void
    {
        $out = $this->scenario([
            self::call('close'),
            self::call('edited'),
        ]);
        self::assertSame(['ok' => true], $out['results'][0]);
        self::assertSame(['ok' => false, 'reason' => 'none'], $out['results'][1]);
        self::assertSame([], $out['changes']);
    }

    public function testCloseOfDirtyNoteReportsDirtyThenClosed(): void
    {
        $out = $this->scenario([
            self::call('open', 'n1'),
            self::edit(['title' => 'Changed']),
            self::call('close'),
            self::call('isDirty'),
        ]);
        self::assertFalse($out['results'][3]);
        self::assertSame([], $out['state']['confirms'], 'close does not prompt');
        self::assertSame(['opened', 'dirty', 'dirty', 'closed'], self::kinds($out));
    }

    public function testCloseCancelsPendingAutosave(): void
    {
        $out = $this->scenario([
            self::call('open', 'n1'),
            self::edit(['title' => 'X']),
            self::call('close'),
            self::advance(300),
        ]);
        self::assertSame([], $out['state']['draftOps']);
        self::assertSame(0, $out['state']['timers']);
    }

    // Dirty

    public function testTitleChangeMarksDirtyAndBackToSavedClearsIt(): void
    {
        $out = $this->scenario([
            self::call('open', 'n1'),
            self::edit(['title' => 'First!']),
            self::call('isDirty'),
            self::edit(['title' => 'First']),
            self::call('isDirty'),
        ]);
        self::assertTrue($out['results'][2]);
        self::assertFalse($out['results'][4]);
        self::assertSame(['opened', 'dirty', 'dirty'], self::kinds($out));
    }

    public function testContentChangeMarksDirty(): void
    {
        $out = $this->scenario([
            self::call('open', 'n1'),
            self::edit(['content' => 'changed']),
            self::call('isDirty'),
        ]);
        self::assertTrue($out['results'][2]);
        self::assertSame(['opened', 'dirty'], self::kinds($out));
    }

    public function testCanonicalBodyIsNotAChange(): void
    {
        $out = $this->scenario([
            self::call('open', 'n1'),
            self::edit(['content' => 'alpha body']),
            self::call('isDirty'),
        ]);
        self::assertFalse($out['results'][2]);
        self::assertSame(['opened'], self::kinds($out));
    }

    public function testDirtyReportedOnlyOnFlip(): void
    {
        $out = $this->scenario([
            self::call('open', 'n1'),
            self::edit(['title' => 'A']),
            self::edit(['title' => 'B']),
            self::edit(['content' => 'C']),
        ]);
        self::assertSame(['opened', 'dirty'], self::kinds($out));
    }

    public function testEditedWithoutChangeIsSilent(): void
    {
        $out = $this->scenario([
            self::call('open', 'n1'),
            self::call('edited'),
        ]);
        self::assertSame(['ok' => true], $out['results'][1]);
        self::assertSame(['opened'], self::kinds($out));
    }

    // Autosave and flush

    public function testAutosaveWritesDraftAfterDebounce(): void
    {
        $out = $this->scenario([
            self::call('open', 'n1'),
            self::edit(['title' => 'Draft']),
            self::advance(299),
            self::call('current'),
            self::advance(1),
        ]);
        self::assertEquals(
            ['title' => 'Draft', 'body' => "alpha body\n", 'base' => self::N1_UPDATED, 'savedAt' => self::CLOCK + 300],
            $out['state']['drafts']['n1'],
        );
        self::assertSame([['op' => 'write', 'id' => 'n1']], $out['state']['draftOps']);
    }

    public function testEditsRestartTheDebounce(): void
    {
        $out = $this->scenario([
            self::call('open', 'n1'),
            self::edit(['title' => 'A']),
            self::advance(200),
            self::edit(['title' => 'AB']),
            self::advance(200),
            self::advance(100),
        ]);
        self::assertSame('AB', $out['state']['drafts']['n1']['title']);
        self::assertSame([['op' => 'write', 'id' => 'n1']], $out['state']['draftOps']);
    }

    public function testBackToSavedRemovesDraftAtOnce(): void
    {
        $out = $this->scenario([
            self::call('open', 'n1'),
            self::edit(['title' => 'Draft']),
            self::advance(300),
            self::edit(['title' => 'First']),
            self::advance(300),
        ]);
        self::assertArrayNotHasKey('n1', $out['state']['drafts']);
        self::assertSame(1, count(array_filter($out['state']['draftOps'], static fn (array $op): bool => $op['op'] === 'write')));
    }

    public function testFlushDraftWritesNowAndCancelsPendingTimer(): void
    {
        $out = $this->scenario([
            self::call('open', 'n1'),
            self::edit(['title' => 'Draft']),
            self::call('flushDraft'),
            self::advance(300),
        ]);
        self::assertSame(['ok' => true], $out['results'][2]);
        self::assertSame([['op' => 'write', 'id' => 'n1']], $out['state']['draftOps']);
        self::assertSame(self::CLOCK, $out['state']['drafts']['n1']['savedAt']);
    }

    public function testFlushDraftWhenCleanRemovesDraft(): void
    {
        $out = $this->scenario([
            self::call('open', 'n1'),
            self::call('flushDraft'),
        ]);
        self::assertSame([['op' => 'remove', 'id' => 'n1']], $out['state']['draftOps']);
    }

    // Discard

    public function testConfirmDiscardOnCleanNoteSkipsPrompt(): void
    {
        $out = $this->scenario([
            self::call('open', 'n1'),
            self::call('confirmDiscard'),
        ]);
        self::assertSame(['ok' => true], $out['results'][1]);
        self::assertSame([], $out['state']['confirms']);
    }

    public function testConfirmDiscardOkRemovesDraftAndCancelsAutosave(): void
    {
        $out = $this->scenario([
            self::call('open', 'n1'),
            self::edit(['title' => 'Draft']),
            self::advance(300),
            self::call('confirmDiscard'),
            self::advance(300),
        ], ['answers' => [true]]);
        self::assertSame(['ok' => true], $out['results'][3]);
        self::assertSame([self::DISCARD_PROMPT], $out['state']['confirms']);
        self::assertSame(
            [['op' => 'write', 'id' => 'n1'], ['op' => 'remove', 'id' => 'n1']],
            $out['state']['draftOps'],
        );
        self::assertArrayNotHasKey('n1', $out['state']['drafts']);
    }

    public function testConfirmDiscardOkCancelsPendingAutosaveWrite(): void
    {
        $out = $this->scenario([
            self::call('open', 'n1'),
            self::edit(['title' => 'Draft']),
            self::call('confirmDiscard'),
            self::advance(300),
        ], ['answers' => [true]]);
        self::assertSame(0, $out['state']['timers']);
        self::assertSame([['op' => 'remove', 'id' => 'n1']], $out['state']['draftOps']);
    }

    public function testConfirmDiscardCancelKeepsEditsAndDraft(): void
    {
        $out = $this->scenario([
            self::call('open', 'n1'),
            self::edit(['title' => 'Draft']),
            self::advance(300),
            self::call('confirmDiscard'),
            self::call('isDirty'),
        ], ['answers' => [false]]);
        self::assertSame(['ok' => false, 'reason' => 'cancelled'], $out['results'][3]);
        self::assertTrue($out['results'][4]);
        self::assertSame([self::DISCARD_PROMPT], $out['state']['confirms']);
        self::assertSame('Draft', $out['state']['drafts']['n1']['title']);
    }

    // Save

    public function testSaveSendsEditsAndUpdatesRecordOnSuccess(): void
    {
        $out = $this->scenario(
            [
                self::call('open', 'n1'),
                self::edit(['title' => 'First v2']),
                self::call('save', []),
                self::call('current'),
                self::call('isDirty'),
            ],
            ['routes' => ['PUT /api/notes/n1/' => [
                self::ok(self::note('n1', 'First v2', "alpha body\n", '2026-06-03T10:00:00Z')),
            ]]],
        );
        self::assertSame(['ok' => true], $out['results'][2]);
        self::assertSame('First v2', $out['results'][3]['savedTitle']);
        self::assertFalse($out['results'][4]);
        self::assertEquals(
            ['title' => 'First v2', 'body' => "alpha body\n", 'updated_at' => self::N1_UPDATED, 'force' => false],
            $out['state']['requests'][1]['data'],
        );
        self::assertSame([['message' => 'Saved', 'isError' => false]], $out['state']['statuses']);
        self::assertSame(['opened', 'dirty', 'saving', 'saving', 'dirty', 'saved'], self::kinds($out));
        self::assertArrayNotHasKey('n1', $out['state']['drafts']);
    }

    public function testSavedTitleFromServerReplacesUnchangedEditorTitle(): void
    {
        $out = $this->scenario(
            [
                self::call('open', 'n1'),
                self::edit(['title' => 'First v2']),
                self::call('save', []),
            ],
            ['routes' => ['PUT /api/notes/n1/' => [
                self::ok(self::note('n1', 'Trimmed', "alpha body\n", '2026-06-03T10:00:00Z')),
            ]]],
        );
        self::assertSame('Trimmed', $out['state']['editor']['title']);
        self::assertSame('Trimmed', $out['state']['current']['savedTitle']);
        self::assertFalse($out['state']['dirty']);
    }

    public function testSaveWhenCleanIsIgnored(): void
    {
        $out = $this->scenario([
            self::call('open', 'n1'),
            self::call('save', []),
        ]);
        self::assertSame(['ok' => false, 'reason' => 'clean'], $out['results'][1]);
        self::assertCount(1, $out['state']['requests']);
        self::assertSame(['opened'], self::kinds($out));
    }

    public function testForcedSaveSendsEvenWhenClean(): void
    {
        $out = $this->scenario(
            [
                self::call('open', 'n1'),
                self::call('save', ['force' => true]),
            ],
            ['routes' => ['PUT /api/notes/n1/' => [
                self::ok(self::note('n1', 'First', "alpha body\n", '2026-06-03T10:00:00Z')),
            ]]],
        );
        self::assertSame(['ok' => true], $out['results'][1]);
        self::assertTrue($out['state']['requests'][1]['data']['force']);
    }

    public function testSaveWhileSavingIsIgnored(): void
    {
        $out = $this->scenario(
            [
                self::call('open', 'n1'),
                self::edit(['title' => 'First v2']),
                self::named('s1', 'save', []),
                self::call('save', []),
                self::call('isSaving'),
                self::resolve(1),
                self::await('s1'),
                self::call('isSaving'),
            ],
            ['routes' => ['PUT /api/notes/n1/' => [
                self::deferred(self::ok(self::note('n1', 'First v2', "alpha body\n", '2026-06-03T10:00:00Z'))),
            ]]],
        );
        self::assertSame(['ok' => false, 'reason' => 'saving'], $out['results'][3]);
        self::assertTrue($out['results'][4]);
        self::assertSame(['ok' => true], $out['results'][6]);
        self::assertFalse($out['results'][7]);
        self::assertCount(2, $out['state']['requests']);
    }

    public function testSaveFailureShowsStatusAndKeepsEdits(): void
    {
        $out = $this->scenario(
            [
                self::call('open', 'n1'),
                self::edit(['title' => 'First v2']),
                self::call('save', []),
                self::call('current'),
            ],
            ['routes' => ['PUT /api/notes/n1/' => [self::failResponse(500, 'boom')]]],
        );
        self::assertSame(['ok' => false, 'reason' => 'failed'], $out['results'][2]);
        self::assertSame([['message' => 'Save failed', 'isError' => true]], $out['state']['statuses']);
        self::assertTrue($out['state']['dirty']);
        self::assertSame('First', $out['results'][3]['savedTitle']);
        self::assertSame(['opened', 'dirty', 'saving', 'saving', 'failed'], self::kinds($out));
        self::assertSame('failed', $out['changes'][4]['reason']);
    }

    public function testConflictOkOverwritesWithForce(): void
    {
        $out = $this->scenario(
            [
                self::call('open', 'n1'),
                self::edit(['title' => 'First v2']),
                self::call('save', []),
            ],
            [
                'answers' => [true],
                'routes' => ['PUT /api/notes/n1/' => [
                    self::failResponse(409, 'conflict'),
                    self::ok(self::note('n1', 'First v2', "alpha body\n", '2026-06-03T10:00:00Z')),
                ]],
            ],
        );
        self::assertSame(['ok' => true], $out['results'][2]);
        self::assertSame([self::SAVED_NOTE_CONFLICT], $out['state']['confirms']);
        self::assertFalse($out['state']['requests'][1]['data']['force']);
        self::assertTrue($out['state']['requests'][2]['data']['force']);
        self::assertSame(self::N1_UPDATED, $out['state']['requests'][2]['data']['updated_at']);
        self::assertFalse($out['state']['dirty']);
        self::assertSame(
            ['opened', 'dirty', 'saving', 'saving', 'saving', 'saving', 'dirty', 'saved'],
            self::kinds($out),
        );
    }

    public function testConflictCancelKeepsEditingWithStatus(): void
    {
        $out = $this->scenario(
            [
                self::call('open', 'n1'),
                self::edit(['title' => 'First v2']),
                self::call('save', []),
                self::call('isDirty'),
                self::call('current'),
            ],
            [
                'answers' => [false],
                'routes' => ['PUT /api/notes/n1/' => [self::failResponse(409, 'conflict')]],
            ],
        );
        self::assertSame(['ok' => false, 'reason' => 'conflict'], $out['results'][2]);
        self::assertSame([['message' => 'Not saved: the note changed on the server', 'isError' => true]], $out['state']['statuses']);
        self::assertCount(2, $out['state']['requests']);
        self::assertTrue($out['results'][3]);
        self::assertSame('First', $out['results'][4]['savedTitle']);
        self::assertSame('First v2', $out['state']['editor']['title']);
        self::assertSame(['opened', 'dirty', 'saving', 'saving', 'failed'], self::kinds($out));
        self::assertSame('conflict', $out['changes'][4]['reason']);
    }

    public function testSaveFinishingAfterAnotherOpenLeavesNewRecordAlone(): void
    {
        $out = $this->scenario(
            [
                self::call('open', 'n1'),
                self::edit(['title' => 'First v2']),
                self::named('s1', 'save', []),
                self::call('open', 'n2'),
                self::resolve(1, ['status' => 200, 'data' => self::note('n1', 'First v2', "alpha body\n", '2026-06-03T10:00:00Z')]),
                self::await('s1'),
                self::call('current'),
            ],
            ['routes' => [
                'PUT /api/notes/n1/' => [self::deferred(self::ok(self::note('n1', 'First v2', "alpha body\n", '2026-06-03T10:00:00Z')))],
            ]],
        );
        self::assertSame(['ok' => true], $out['results'][3]);
        self::assertSame(['ok' => false, 'reason' => 'stale'], $out['results'][5]);
        self::assertEquals(['id' => 'n2', 'type' => 'markdown', 'binned' => false, 'savedTitle' => 'Second'], $out['results'][6]);
        self::assertSame('Second', $out['state']['editor']['title']);
        self::assertFalse($out['state']['dirty']);
        self::assertFalse($out['state']['saving']);
        self::assertSame([], $out['state']['statuses']);
        self::assertSame(['opened', 'dirty', 'saving', 'dirty', 'opened', 'saving'], self::kinds($out));
    }

    public function testTitleEditedDuringSaveIsKeptAndStaysDirty(): void
    {
        $out = $this->scenario(
            [
                self::call('open', 'n1'),
                self::edit(['title' => 'First v2']),
                self::named('s1', 'save', []),
                self::edit(['title' => 'First v3']),
                self::resolve(1, ['status' => 200, 'data' => self::note('n1', 'First v2', "alpha body\n", '2026-06-03T10:00:00Z')]),
                self::await('s1'),
            ],
            ['routes' => [
                'PUT /api/notes/n1/' => [self::deferred(self::ok(self::note('n1', 'First v2', "alpha body\n", '2026-06-03T10:00:00Z')))],
            ]],
        );
        self::assertSame(['ok' => true], $out['results'][5]);
        self::assertSame('First v3', $out['state']['editor']['title']);
        self::assertSame('First v2', $out['state']['current']['savedTitle']);
        self::assertTrue($out['state']['dirty']);
        self::assertSame(['opened', 'dirty', 'saving', 'saving', 'saved'], self::kinds($out));
    }

    // onChange

    public function testOpenedIsReportedOncePerSuccessfulOpen(): void
    {
        $out = $this->scenario([
            self::call('open', 'n1'),
            self::call('open', 'n2'),
            self::call('open', 'n2'),
        ]);
        self::assertSame(['opened', 'opened'], self::kinds($out));
        self::assertSame('n2', $out['changes'][1]['id']);
    }

    public function testFailedOpenAfterOpenKeepsTheOpenDocumentAndReportsFailed(): void
    {
        $out = $this->scenario([
            self::call('open', 'n1'),
            self::call('open', 'ghost'),
        ]);
        self::assertSame(['opened', 'failed'], self::kinds($out));
    }
}
