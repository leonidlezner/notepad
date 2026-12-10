<?php

declare(strict_types=1);

namespace Notebook\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Contract of the pure module public/static/notes/js/tree-operations.js, which exports createTreeOperations(ports).
 * The ES module is run with node (skipped when node is missing). The module imports nothing: every side effect goes
 * through the ports below. The model and the selection are the REAL instances (tree-model.js, tree-selection.js);
 * the driver only wraps their mutating methods to log the calls, so the order of side effects can be asserted.
 *
 * Ports (all injected):
 *   api(method, url, data) -> Promise<{status, ok, data}>        ok is true for 2xx.
 *   confirm(message) -> boolean (synchronous).
 *   status(message, isError).
 *   reload() -> Promise       the tree reload (the server tree, which also reloads the bin).
 *   model, selection          the real instances.
 *   doc { current() -> {id, binned}|null, isDirty(), confirmDiscard() -> {ok}, flushDraft(), open(id, opts) -> Promise,
 *         close() }
 *   drafts { ids() -> [noteId], remove(id) }
 *   bin { reload() -> Promise, count() -> folders plus notes in the bin }
 *   label(type) -> string     the label of a document type ("note" for markdown).
 *   ui { focusTitle(), focusTitleIfOutsideEditor(), revealRow(type, id), focusRow(type, id) }
 *   onChange({kind})          kind: 'edit-started' | 'edit-ended' | 'edit-changed'.
 *
 * Contract decisions (the implementer follows these):
 *   Edit session. editing() -> {mode: 'rename', id, parent: null, value} | {mode: 'create', id: null, parent, value} | null.
 *     Lazy reconcile: a rename session whose folder is no longer in the model, or a create session whose parent is not
 *     null and not an open folder row in selection.visibleRows(), is dropped silently (no onChange). input(), commit()
 *     and cancel() reconcile first, so a dropped session behaves as no session at all.
 *   createFolder() computes the target folder BEFORE it settles an open session (so the new session's parent is the
 *     folder that was targeted, not the folder the settled commit may have created).
 *   startRename(id) / createFolder(): settle an open session first: with text (trimmed) it is committed, otherwise
 *     cancelled (cancelling a rename focuses its row, cancelling a create does not). Then reveal the target (create),
 *     or reload when the folder is missing (rename), then start the session and announce 'edit-started'.
 *   'edit-ended' is announced when a session ends by commit or cancel, before its request or focus call.
 *   'edit-changed' is never announced (input() is silent). Documented ambiguity; the implementer may drop the kind.
 *   Outcomes (every async intent resolves to one of these):
 *     createDocument: {ok: true} | {ok: false, reason: 'cancelled' | 'failed'}
 *     createFolder: {ok: true}
 *     startRename: {ok: true} | {ok: false, reason: 'missing'}
 *     renameSelected: {ok: true} | {ok: false, reason: 'none'}   (a note: {ok: true}, no session)
 *     input(value): {ok: true} | {ok: false, reason: 'none'}
 *     commit(): {ok: true} | {ok: false, reason: 'none' | 'empty' | 'unchanged' | 'failed'}
 *     cancel(): {ok: true} | {ok: false, reason: 'none'}
 *     deleteSelected: {ok: true} | {ok: false, reason: 'none' | 'missing' | 'cancelled' | 'failed'}
 *     move(items, target): {ok: true} | {ok: false, reason: 'empty' | 'refused' | 'failed'}
 *     restore(type, id): {ok: true} | {ok: false, reason: 'not-found' | 'failed'}
 *     emptyBin(): {ok: true} | {ok: false, reason: 'empty' | 'cancelled' | 'failed'}
 *   'none' means nothing was selected, there was no session, or the session was dropped. 'missing' means the item is
 *   not in the local model: only reload() happens. A 404 on restore is 'not-found'; any other failure is 'failed'.
 *   Rules of the flows (exact texts and order are asserted by the tests):
 *     Delete of one note: confirm, DELETE /api/notes/<id>/; failure: status, no reload. Success: close the open note if
 *       deleted, drafts.remove for each deleted note, model.removeItems, bin.reload, selection.clear.
 *     Delete of one folder: the local folder missing -> reload only; GET /api/folders/<id>/ (failure: status and reload);
 *       confirm with the server counts; DELETE /api/folders/<id>/ (failure: status, no reload); success as above with
 *       the notes inside the folder.
 *     Delete of several items: confirm (the drafts or dirty-note warning), POST /api/delete/ with the top-level items
 *       (failure: status and reload); success as above.
 *     Move: POST /api/move/ (failure: status and reload); success model.moveItems, then selection.reveal(target)
 *       when the target is a folder. A move of items the model does not know changes nothing in the model.
 *     Restore: POST /api/bin/restore/ (failure: status and reload); success: reload(), then doc.open(id, {nav:'replace'})
 *       when the open document is binned and its note exists again, else selection.reveal(parent) (when there is one)
 *       and selection.selectOnly(type, id). Both success paths end with status 'Restored'.
 *     Empty bin: nothing to do when the count is 0; confirm; DELETE /api/bin/ (failure: status, no reload); success:
 *       doc.close when the open document is binned, bin.reload, status 'Bin emptied'.
 *     Create document: doc.confirmDiscard() first (cancelled: nothing else). POST /api/notes/ with {folder, type} (failure:
 *       doc.flushDraft, status, no reload). Success: model.addNote, selection.reveal(folder) when there is one,
 *       selection.selectOnly('note', id), doc.open(id) (no options), ui.focusTitleIfOutsideEditor().
 *   Texts (exact): 'Could not create the document'; 'Could not rename the folder'; 'Could not create the folder';
 *     'Could not delete the note'; 'Could not delete the folder'; 'Could not delete the selected items';
 *     'Could not move the selected items'; 'Item not found in the bin'; 'Could not restore'; 'Restored';
 *     'Could not empty the bin'; 'Bin emptied'.
 *   Confirm texts (exact):
 *     single note: 'Move the <label> "<title>" to the bin?'
 *     single folder: 'Move the folder "<name>" and everything in it to the bin?\n\n<notes> item(s) and <subfolders>
 *       subfolder(s) will be moved.' (the counts come from the server)
 *     several: 'Move <notes> item(s) and <folders> folder(s) to the bin? This includes everything inside the selected
 *       folders.' plus '\n\nSome of these notes have unsaved changes, which will be lost.' when a draft exists for a
 *       deleted note, or the open note is deleted and dirty.
 *     empty bin: 'Permanently delete everything in the bin (<count> item(s))? This cannot be undone.'
 *   Forgetting notes: doc.close() only when the open document is among the deleted notes; drafts.remove(id) for every
 *     deleted note id, in model order.
 *
 * Log: every port call is recorded in order as {port, op, ...}. The trace() helper turns the log into one line per call:
 *   "POST /api/notes/", "confirm: <message>", "status[error]: <message>" (status: <message> when not an error),
 *   "reload", "bin.reload", "drafts.remove <id>", "doc.<op> [<id>] [<nav>]", "model.<op>:<ids>",
 *   "selection.selectOnly:<type>:<id>", "selection.reveal:<id>", "selection.clear", "ui.<op>[:<type>:<id>]",
 *   "change:<kind>".
 *
 * Scenario (JSON to the driver stdin): folders, notes (the initial model), routes ({"METHOD /url": [response, ...]},
 *   last one repeats; unknown routes answer 599; response = {status, data, defer?}), answers (confirm answers queue,
 *   default false), doc ({current, dirty, discardOk}), drafts (note ids), bin (count), serverTree (what reload() loads
 *   into the model, when set).
 *   steps: {call, args, name?} calls an intent (with name the promise is stored); {await}; {resolve: index, with?}
 *   answers a deferred api request; {answers}; {sel, args} calls a selection method directly (not logged); {model,
 *   args} calls a model method directly (not logged); {doc: {...}} changes the fake doc; {bin: n}; {drafts: [...]};
 *   {freeze: true|false} freezes the view the selection reads (a stale selection).
 * Output: {results (one per step), log, changes (every onChange payload), state: {folders, notes, selection (snapshot),
 *   editing (query at the end), doc, dirty, drafts, bin}}.
 *
 * Fixtures: folders f1 "Work" (root), f2 "Plans" (in f1), f3 "Archive" (root, empty). Notes n1 "First" (root,
 * markdown), n2 "Second" (in f1, markdown), n3 "Feed" (in f2, feed).
 */
final class TreeOperationsTest extends TestCase
{
    private const MODULE = __DIR__ . '/../public/static/notes/js/tree-operations.js';
    private const MODEL = __DIR__ . '/../public/static/notes/js/tree-model.js';
    private const SELECTION = __DIR__ . '/../public/static/notes/js/tree-selection.js';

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
      const log = [];
      const record = (entry) => { log.push(plain(entry)); };
      const changes = [];
      const requests = [];
      const hits = {};
      const routes = scenario.routes || {};
      const answers = [...(scenario.answers || [])];
      const pending = {};
      const labels = { markdown: 'note', feed: 'feed', excalidraw: 'drawing' };
      const drafts = [...(scenario.drafts || [])];
      const docState = { current: null, dirty: false, discardOk: true, ...(scenario.doc || {}) };
      const binState = { count: scenario.bin || 0 };
      let frozen = null;

      const rawModel = createTreeModel();
      rawModel.load({ folders: scenario.folders || [], notes: scenario.notes || [] });
      const rawSelection = createTreeSelection({
        read: () => frozen || { folders: rawModel.folders(), notes: rawModel.notes() },
      });
      const spy = (target, port, methods) => new Proxy(target, {
        get(obj, key) {
          const value = obj[key];
          if (typeof value !== 'function') return value;
          if (!methods.includes(key)) return value.bind(obj);
          return (...args) => {
            record({ port, op: key, args });
            return value.apply(obj, args);
          };
        },
      });

      const apiPort = (method, url, data) => {
        const key = `${method} ${url}`;
        hits[key] = (hits[key] || 0) + 1;
        const list = routes[key] || [];
        const scripted = list.length
          ? list[Math.min(hits[key], list.length) - 1]
          : { status: 599, data: { error: 'no route ' + key } };
        const entry = { scripted, resolve: null };
        requests.push(entry);
        record({ port: 'api', method, url, data });
        const respond = (r) => ({ status: r.status, ok: r.status >= 200 && r.status < 300, data: plain(r.data) });
        if (scripted.defer) return new Promise((resolve) => { entry.resolve = (r) => resolve(respond(r)); });
        return Promise.resolve(respond(scripted));
      };

      const reload = async () => {
        record({ port: 'reload' });
        if (scenario.serverTree) rawModel.load(scenario.serverTree);
      };

      const ports = {
        api: apiPort,
        confirm: (message) => {
          const answer = answers.length ? !!answers.shift() : false;
          record({ port: 'confirm', message, answer });
          return answer;
        },
        status: (message, isError) => record({ port: 'status', message, isError: !!isError }),
        reload,
        model: spy(rawModel, 'model', ['addNote', 'addFolder', 'renameFolder', 'moveItems', 'removeItems']),
        selection: spy(rawSelection, 'selection', ['reveal', 'selectOnly', 'clear']),
        doc: {
          current: () => (docState.current ? { ...docState.current } : null),
          isDirty: () => docState.dirty,
          confirmDiscard: () => { record({ port: 'doc', op: 'confirmDiscard' }); return { ok: docState.discardOk }; },
          flushDraft: () => { record({ port: 'doc', op: 'flushDraft' }); },
          open: async (id, opts) => {
            record({ port: 'doc', op: 'open', id, opts: opts || null });
            docState.current = { id, binned: false };
            docState.dirty = false;
            return { ok: true };
          },
          close: () => { record({ port: 'doc', op: 'close' }); docState.current = null; },
        },
        drafts: {
          ids: () => [...drafts],
          remove: (id) => {
            record({ port: 'drafts', op: 'remove', id });
            const at = drafts.indexOf(id);
            if (at >= 0) drafts.splice(at, 1);
          },
        },
        bin: {
          reload: async () => { record({ port: 'bin', op: 'reload' }); },
          count: () => binState.count,
        },
        label: (type) => labels[type] || 'document',
        ui: {
          focusTitle: () => record({ port: 'ui', op: 'focusTitle' }),
          focusTitleIfOutsideEditor: () => record({ port: 'ui', op: 'focusTitleIfOutsideEditor' }),
          revealRow: (type, id) => record({ port: 'ui', op: 'revealRow', type, id }),
          focusRow: (type, id) => record({ port: 'ui', op: 'focusRow', type, id }),
        },
        onChange: (change) => {
          changes.push(plain(change));
          record({ port: 'onChange', kind: change.kind });
        },
      };

      const ops = mod.createTreeOperations(ports);
      const results = [];
      for (const step of scenario.steps) {
        try {
          if (step.call) {
            const value = ops[step.call](...(step.args || []));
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
          } else if (step.answers) {
            answers.push(...step.answers);
            results.push(null);
          } else if (step.sel) {
            results.push(plain(rawSelection[step.sel](...(step.args || []))));
          } else if (step.model) {
            results.push(plain(rawModel[step.model](...(step.args || []))));
          } else if (step.doc) {
            Object.assign(docState, step.doc);
            results.push(null);
          } else if (step.bin !== undefined) {
            binState.count = step.bin;
            results.push(null);
          } else if (step.drafts) {
            drafts.splice(0, drafts.length, ...step.drafts);
            results.push(null);
          } else if (step.freeze !== undefined) {
            frozen = step.freeze ? { folders: plain(rawModel.folders()), notes: plain(rawModel.notes()) } : null;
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
        changes,
        state: {
          folders: rawModel.folders(),
          notes: rawModel.notes(),
          selection: plain(rawSelection.snapshot()),
          editing: plain(ops.editing()),
          doc: docState.current ? { ...docState.current } : null,
          dirty: docState.dirty,
          drafts: [...drafts],
          bin: binState.count,
        },
      }));
    });
    JS;

    private static ?bool $nodeAvailable = null;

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
    private static function serverTree(array $extraNotes = [], array $extraFolders = []): array
    {
        return [
            'folders' => array_merge(self::folders(), $extraFolders),
            'notes' => array_merge(self::notes(), $extraNotes),
        ];
    }

    private static function noteRecord(string $id, string $title, ?string $folder, string $type = 'markdown'): array
    {
        return ['id' => $id, 'title' => $title, 'folder' => $folder, 'type' => $type];
    }

    private static function folderRecord(string $id, string $name, ?string $parent): array
    {
        return ['id' => $id, 'name' => $name, 'parent' => $parent];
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

    // Steps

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

    private static function answers(bool ...$answers): array
    {
        return ['answers' => $answers];
    }

    /** Selection method called directly, not logged (sets up the selection). */
    private static function sel(string $method, mixed ...$args): array
    {
        return ['sel' => $method, 'args' => $args];
    }

    /** Model method called directly, not logged (changes the data behind the module's back). */
    private static function modelStep(string $method, mixed ...$args): array
    {
        return ['model' => $method, 'args' => $args];
    }

    private static function freeze(bool $on): array
    {
        return ['freeze' => $on];
    }

    private static function docState(array $fields): array
    {
        return ['doc' => (object) $fields];
    }

    private static function binCount(int $count): array
    {
        return ['bin' => $count];
    }

    /** @return array{folders: list<array<string, mixed>>, notes: list<array<string, mixed>>} */
    private static function items(array $items): array
    {
        return $items;
    }

    /**
     * Runs the steps on a fresh module instance. $setup keys: folders, notes, routes, answers, doc, drafts, bin,
     * serverTree.
     *
     * @param list<array<string, mixed>> $steps
     * @param array<string, mixed> $setup
     * @return array{results: list<mixed>, log: list<array<string, mixed>>, changes: list<array<string, mixed>>, state: array<string, mixed>}
     */
    private function scenario(array $steps, array $setup = []): array
    {
        if (!self::nodeAvailable()) {
            self::markTestSkipped('node is not installed');
        }
        $scenario = [
            'folders' => $setup['folders'] ?? self::folders(),
            'notes' => $setup['notes'] ?? self::notes(),
            'routes' => $setup['routes'] ?? [],
            'answers' => $setup['answers'] ?? [],
            'doc' => $setup['doc'] ?? ['current' => null, 'dirty' => false, 'discardOk' => true],
            'drafts' => $setup['drafts'] ?? [],
            'bin' => $setup['bin'] ?? 0,
            'serverTree' => $setup['serverTree'] ?? null,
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

    /**
     * One line per port call, see the header.
     *
     * @return list<string>
     */
    private static function trace(array $out): array
    {
        return array_map(static function (array $e): string {
            $args = $e['args'] ?? [];
            return match ($e['port']) {
                'api' => $e['method'] . ' ' . $e['url'],
                'confirm' => 'confirm: ' . $e['message'],
                'status' => 'status' . ($e['isError'] ? '[error]' : '') . ': ' . $e['message'],
                'reload' => 'reload',
                'bin' => 'bin.' . $e['op'],
                'drafts' => 'drafts.' . $e['op'] . ' ' . $e['id'],
                'doc' => 'doc.' . $e['op']
                    . (isset($e['id']) ? ' ' . $e['id'] : '')
                    . (is_array($e['opts'] ?? null) ? ' ' . $e['opts']['nav'] : ''),
                'model' => match ($e['op']) {
                    'renameFolder' => "model.renameFolder:{$args[0]}={$args[1]}",
                    'moveItems' => 'model.moveItems:' . self::ids($args[0]) . '->' . ($args[1] ?? 'root'),
                    'removeItems' => 'model.removeItems:' . self::ids($args[0]),
                    default => 'model.' . $e['op'] . ':' . $args[0]['id'],
                },
                'selection' => match ($e['op']) {
                    'selectOnly' => "selection.selectOnly:{$args[0]}:{$args[1]}",
                    'reveal' => "selection.reveal:{$args[0]}",
                    default => 'selection.' . $e['op'],
                },
                'ui' => match ($e['op']) {
                    'revealRow', 'focusRow' => "ui.{$e['op']}:{$e['type']}:{$e['id']}",
                    default => 'ui.' . $e['op'],
                },
                'onChange' => 'change:' . $e['kind'],
                default => 'unknown:' . $e['port'],
            };
        }, $out['log']);
    }

    /** @param array<int, array<string, mixed>> $items */
    private static function ids(array $items): string
    {
        return implode(',', array_column($items, 'id'));
    }

    /** @return array<string, mixed> */
    private static function folder(array $out, string $id): array
    {
        return array_values(array_filter($out['state']['folders'], static fn (array $f): bool => $f['id'] === $id))[0];
    }

    /** @return list<string> */
    private static function kinds(array $out): array
    {
        return array_column($out['changes'], 'kind');
    }

    /** @return list<array<string, mixed>> */
    private static function apiCalls(array $out): array
    {
        return array_values(array_filter($out['log'], static fn (array $e): bool => $e['port'] === 'api'));
    }

    private const DELETE_NOTE_PROMPT = 'Move the note "First" to the bin?';

    private const FOLDER_DELETE_PROMPT = "Move the folder \"Work\" and everything in it to the bin?\n\n2 item(s) and 1 subfolder(s) will be moved.";

    private const EMPTY_BIN_PROMPT = 'Permanently delete everything in the bin (3 item(s))? This cannot be undone.';

    private const SEVERAL_PROMPT = ' to the bin? This includes everything inside the selected folders.';

    private const WARNING = "\n\nSome of these notes have unsaved changes, which will be lost.";

    // Module contract

    public function testModuleImportsNothing(): void
    {
        self::assertFileExists(self::MODULE, 'tree-operations.js does not exist yet');
        $source = (string) file_get_contents(self::MODULE);
        self::assertDoesNotMatchRegularExpression('/^\s*import\b/m', 'the module must import nothing');
        self::assertDoesNotMatchRegularExpression('/\bfetch\s*\(|document\.|localStorage|\bstate\.js\b/', 'no DOM, storage or fetch');
    }

    // createDocument

    public function testCreateDocumentStopsWhenDiscardIsCancelled(): void
    {
        $out = $this->scenario(
            [self::call('createDocument', 'markdown')],
            ['doc' => ['current' => ['id' => 'n1', 'binned' => false], 'dirty' => true, 'discardOk' => false]],
        );
        self::assertSame(['ok' => false, 'reason' => 'cancelled'], $out['results'][0]);
        self::assertSame(['doc.confirmDiscard'], self::trace($out));
    }

    public function testCreateDocumentFailureFlushesDraftAndReportsWithoutReload(): void
    {
        $out = $this->scenario(
            [self::call('createDocument', 'markdown')],
            ['routes' => ['POST /api/notes/' => [self::failure(500)]]],
        );
        self::assertSame(['ok' => false, 'reason' => 'failed'], $out['results'][0]);
        self::assertSame([
            'doc.confirmDiscard',
            'POST /api/notes/',
            'doc.flushDraft',
            'status[error]: Could not create the document',
        ], self::trace($out));
        self::assertSame(['folder' => null, 'type' => 'markdown'], self::apiCalls($out)[0]['data']);
        self::assertCount(3, $out['state']['notes']);
    }

    public function testCreateDocumentInFolderAddsRevealsSelectsOpensAndFocusesInOrder(): void
    {
        $out = $this->scenario(
            [
                self::sel('selectOnly', 'folder', 'f1'),
                self::call('createDocument', 'markdown'),
            ],
            ['routes' => ['POST /api/notes/' => [self::ok(self::noteRecord('n4', 'Untitled', 'f1'))]]],
        );
        self::assertSame(['ok' => true], $out['results'][1]);
        self::assertSame(['folder' => 'f1', 'type' => 'markdown'], self::apiCalls($out)[0]['data']);
        self::assertSame([
            'doc.confirmDiscard',
            'POST /api/notes/',
            'model.addNote:n4',
            'selection.reveal:f1',
            'selection.selectOnly:note:n4',
            'doc.open n4',
            'ui.focusTitleIfOutsideEditor',
        ], self::trace($out));
        self::assertSame([['type' => 'note', 'id' => 'n4']], $out['state']['selection']['selection']);
        self::assertContains('n4', array_column($out['state']['notes'], 'id'));
    }

    public function testCreateDocumentAtRootSkipsRevealAndSendsNullFolder(): void
    {
        $out = $this->scenario(
            [self::call('createDocument', 'markdown')],
            ['routes' => ['POST /api/notes/' => [self::ok(self::noteRecord('n4', 'Untitled', null))]]],
        );
        self::assertSame(['folder' => null, 'type' => 'markdown'], self::apiCalls($out)[0]['data']);
        self::assertSame([
            'doc.confirmDiscard',
            'POST /api/notes/',
            'model.addNote:n4',
            'selection.selectOnly:note:n4',
            'doc.open n4',
            'ui.focusTitleIfOutsideEditor',
        ], self::trace($out));
    }

    public function testCreateDocumentUsesTheFolderOfTheAnchorNote(): void
    {
        $out = $this->scenario(
            [
                self::sel('selectOnly', 'note', 'n2'),
                self::call('createDocument', 'markdown'),
            ],
            ['routes' => ['POST /api/notes/' => [self::ok(self::noteRecord('n4', 'Untitled', 'f1'))]]],
        );
        self::assertSame('f1', self::apiCalls($out)[0]['data']['folder']);
        self::assertContains('selection.reveal:f1', self::trace($out));
    }

    public function testCreateDocumentSendsTheRequestedType(): void
    {
        $out = $this->scenario(
            [self::call('createDocument', 'feed')],
            ['routes' => ['POST /api/notes/' => [self::ok(self::noteRecord('n4', 'Untitled', null, 'feed'))]]],
        );
        self::assertSame('feed', self::apiCalls($out)[0]['data']['type']);
        self::assertSame('feed', array_values(array_filter($out['state']['notes'], static fn ($n) => $n['id'] === 'n4'))[0]['type']);
    }

    // createFolder and startRename

    public function testCreateFolderRevealsTheTargetFolderAndStartsCreateSession(): void
    {
        $out = $this->scenario([
            self::sel('selectOnly', 'folder', 'f2'),
            self::call('createFolder'),
            self::call('editing'),
        ]);
        self::assertSame(['ok' => true], $out['results'][1]);
        self::assertSame(['mode' => 'create', 'id' => null, 'parent' => 'f2', 'value' => ''], $out['results'][2]);
        self::assertSame(['selection.reveal:f2', 'change:edit-started'], self::trace($out));
        self::assertEqualsCanonicalizing(['f1', 'f2'], $out['state']['selection']['expanded']);
    }

    public function testCreateFolderAtRootStartsSessionWithoutReveal(): void
    {
        $out = $this->scenario([self::call('createFolder'), self::call('editing')]);
        self::assertSame(['mode' => 'create', 'id' => null, 'parent' => null, 'value' => ''], $out['results'][1]);
        self::assertSame(['change:edit-started'], self::trace($out));
    }

    public function testCreateFolderWithNoteSelectedCreatesInsideTheNoteFolder(): void
    {
        $out = $this->scenario([
            self::sel('selectOnly', 'note', 'n2'),
            self::call('createFolder'),
            self::call('editing'),
        ]);
        self::assertSame('f1', $out['results'][2]['parent']);
        self::assertSame(['selection.reveal:f1', 'change:edit-started'], self::trace($out));
    }

    public function testStartRenameStartsSessionWithTheFolderName(): void
    {
        $out = $this->scenario([self::call('startRename', 'f2'), self::call('editing')]);
        self::assertSame(['ok' => true], $out['results'][0]);
        self::assertSame(['mode' => 'rename', 'id' => 'f2', 'parent' => null, 'value' => 'Plans'], $out['results'][1]);
        self::assertSame(['change:edit-started'], self::trace($out));
    }

    public function testStartRenameOfMissingFolderReloadsWithoutSession(): void
    {
        $out = $this->scenario([self::call('startRename', 'zzz'), self::call('editing')]);
        self::assertSame(['ok' => false, 'reason' => 'missing'], $out['results'][0]);
        self::assertNull($out['results'][1]);
        self::assertSame(['reload'], self::trace($out));
    }

    public function testStartRenameWithTextCommitsTheOpenEditFirst(): void
    {
        $out = $this->scenario(
            [
                self::call('startRename', 'f1'),
                self::call('input', 'Renamed'),
                self::call('startRename', 'f3'),
                self::call('editing'),
            ],
            ['routes' => ['PATCH /api/folders/f1/' => [self::ok(self::folderRecord('f1', 'Renamed', null))]]],
        );
        self::assertSame([
            'change:edit-started',
            'change:edit-ended',
            'PATCH /api/folders/f1/',
            'model.renameFolder:f1=Renamed',
            'ui.revealRow:folder:f1',
            'change:edit-started',
        ], self::trace($out));
        self::assertSame(['mode' => 'rename', 'id' => 'f3', 'parent' => null, 'value' => 'Archive'], $out['results'][3]);
    }

    public function testStartRenameWithoutTextCancelsTheOpenEditAndFocusesItsRow(): void
    {
        $out = $this->scenario([
            self::call('startRename', 'f1'),
            self::call('input', ''),
            self::call('startRename', 'f3'),
        ]);
        self::assertSame([
            'change:edit-started',
            'change:edit-ended',
            'ui.focusRow:folder:f1',
            'change:edit-started',
        ], self::trace($out));
    }

    public function testCreateFolderWithBlankTextCancelsTheOpenCreateWithoutFocus(): void
    {
        $out = $this->scenario([
            self::call('createFolder'),
            self::call('input', '   '),
            self::call('createFolder'),
        ]);
        self::assertSame(['change:edit-started', 'change:edit-ended', 'change:edit-started'], self::trace($out));
    }

    public function testCreateFolderWithTextCommitsTheOpenCreateFirst(): void
    {
        $out = $this->scenario(
            [
                self::call('createFolder'),
                self::call('input', 'Ideas'),
                self::call('createFolder'),
            ],
            ['routes' => ['POST /api/folders/' => [self::ok(self::folderRecord('f4', 'Ideas', null))]]],
        );
        self::assertSame([
            'change:edit-started',
            'change:edit-ended',
            'POST /api/folders/',
            'model.addFolder:f4',
            'selection.reveal:f4',
            'selection.selectOnly:folder:f4',
            'ui.revealRow:folder:f4',
            'change:edit-started',
        ], self::trace($out));
    }

    // input, commit, cancel

    public function testInputStoresTheValueSilently(): void
    {
        $out = $this->scenario([
            self::call('startRename', 'f1'),
            self::call('input', 'Renamed'),
            self::call('editing'),
        ]);
        self::assertSame(['ok' => true], $out['results'][1]);
        self::assertSame('Renamed', $out['results'][2]['value']);
        self::assertSame(['change:edit-started'], self::trace($out));
    }

    public function testInputWithoutSessionReturnsNone(): void
    {
        $out = $this->scenario([self::call('input', 'x')]);
        self::assertSame(['ok' => false, 'reason' => 'none'], $out['results'][0]);
        self::assertSame([], self::trace($out));
    }

    public function testCommitRenameTrimsTheNameAndPatchesOnSuccess(): void
    {
        $out = $this->scenario(
            [
                self::call('startRename', 'f1'),
                self::call('input', '  Renamed  '),
                self::call('commit'),
            ],
            ['routes' => ['PATCH /api/folders/f1/' => [self::ok(self::folderRecord('f1', 'Renamed', null))]]],
        );
        self::assertSame(['ok' => true], $out['results'][2]);
        self::assertSame(['name' => 'Renamed'], self::apiCalls($out)[0]['data']);
        self::assertSame([
            'change:edit-started',
            'change:edit-ended',
            'PATCH /api/folders/f1/',
            'model.renameFolder:f1=Renamed',
            'ui.revealRow:folder:f1',
        ], self::trace($out));
        self::assertSame('Renamed', self::folder($out, 'f1')['name']);
        self::assertNull($out['state']['editing']);
    }

    public function testCommitRenameFailureKeepsTheModelAndReportsWithRowReveal(): void
    {
        $out = $this->scenario(
            [
                self::call('startRename', 'f1'),
                self::call('input', 'Renamed'),
                self::call('commit'),
            ],
            ['routes' => ['PATCH /api/folders/f1/' => [self::failure(422, 'bad name')]]],
        );
        self::assertSame(['ok' => false, 'reason' => 'failed'], $out['results'][2]);
        self::assertSame([
            'change:edit-started',
            'change:edit-ended',
            'PATCH /api/folders/f1/',
            'status[error]: Could not rename the folder',
            'ui.revealRow:folder:f1',
        ], self::trace($out));
        self::assertSame('Work', self::folder($out, 'f1')['name']);
    }

    public function testCommitRenameWithEmptyNameOnlyEndsTheSession(): void
    {
        $out = $this->scenario([
            self::call('startRename', 'f1'),
            self::call('input', '   '),
            self::call('commit'),
            self::call('editing'),
        ]);
        self::assertSame(['ok' => false, 'reason' => 'empty'], $out['results'][2]);
        self::assertNull($out['results'][3]);
        self::assertSame(['change:edit-started', 'change:edit-ended'], self::trace($out));
    }

    public function testCommitRenameWithUnchangedNameOnlyEndsTheSession(): void
    {
        $out = $this->scenario([
            self::call('startRename', 'f1'),
            self::call('input', 'Work'),
            self::call('commit'),
        ]);
        self::assertSame(['ok' => false, 'reason' => 'unchanged'], $out['results'][2]);
        self::assertSame(['change:edit-started', 'change:edit-ended'], self::trace($out));
    }

    public function testCommitCreateAtRootPostsNullParentAndSelectsTheNewFolder(): void
    {
        $out = $this->scenario(
            [
                self::call('createFolder'),
                self::call('input', 'Ideas'),
                self::call('commit'),
            ],
            ['routes' => ['POST /api/folders/' => [self::ok(self::folderRecord('f4', 'Ideas', null))]]],
        );
        self::assertSame(['ok' => true], $out['results'][2]);
        self::assertSame(['name' => 'Ideas', 'parent' => null], self::apiCalls($out)[0]['data']);
        self::assertSame([
            'change:edit-started',
            'change:edit-ended',
            'POST /api/folders/',
            'model.addFolder:f4',
            'selection.reveal:f4',
            'selection.selectOnly:folder:f4',
            'ui.revealRow:folder:f4',
        ], self::trace($out));
        self::assertSame([['type' => 'folder', 'id' => 'f4']], $out['state']['selection']['selection']);
    }

    public function testCommitCreateInsideFolderPostsItsParent(): void
    {
        $out = $this->scenario(
            [
                self::sel('selectOnly', 'folder', 'f1'),
                self::call('createFolder'),
                self::call('input', 'Ideas'),
                self::call('commit'),
            ],
            ['routes' => ['POST /api/folders/' => [self::ok(self::folderRecord('f4', 'Ideas', 'f1'))]]],
        );
        self::assertSame(['name' => 'Ideas', 'parent' => 'f1'], self::apiCalls($out)[0]['data']);
        self::assertSame([
            'selection.reveal:f1',
            'change:edit-started',
            'change:edit-ended',
            'POST /api/folders/',
            'model.addFolder:f4',
            'selection.reveal:f4',
            'selection.selectOnly:folder:f4',
            'ui.revealRow:folder:f4',
        ], self::trace($out));
    }

    public function testCommitCreateFailureReportsWithoutReveal(): void
    {
        $out = $this->scenario(
            [
                self::call('createFolder'),
                self::call('input', 'Ideas'),
                self::call('commit'),
            ],
            ['routes' => ['POST /api/folders/' => [self::failure(409, 'exists')]]],
        );
        self::assertSame(['ok' => false, 'reason' => 'failed'], $out['results'][2]);
        self::assertSame([
            'change:edit-started',
            'change:edit-ended',
            'POST /api/folders/',
            'status[error]: Could not create the folder',
        ], self::trace($out));
        self::assertCount(3, $out['state']['folders']);
    }

    public function testCommitCreateWithEmptyNameOnlyEndsTheSession(): void
    {
        $out = $this->scenario([
            self::call('createFolder'),
            self::call('input', ''),
            self::call('commit'),
        ]);
        self::assertSame(['ok' => false, 'reason' => 'empty'], $out['results'][2]);
        self::assertSame(['change:edit-started', 'change:edit-ended'], self::trace($out));
    }

    public function testSecondCommitSendsNoRequest(): void
    {
        $out = $this->scenario(
            [
                self::call('startRename', 'f1'),
                self::call('input', 'Renamed'),
                self::named('first', 'commit'),
                self::call('commit'),
                self::resolve(0),
                self::await('first'),
            ],
            ['routes' => ['PATCH /api/folders/f1/' => [self::deferred(self::ok(self::folderRecord('f1', 'Renamed', null)))]]],
        );
        self::assertSame(['ok' => false, 'reason' => 'none'], $out['results'][3]);
        self::assertSame(['ok' => true], $out['results'][5]);
        self::assertSame([
            'change:edit-started',
            'change:edit-ended',
            'PATCH /api/folders/f1/',
            'model.renameFolder:f1=Renamed',
            'ui.revealRow:folder:f1',
        ], self::trace($out));
    }

    public function testCancelOfRenameFocusesTheRow(): void
    {
        $out = $this->scenario([
            self::call('startRename', 'f1'),
            self::call('cancel'),
            self::call('editing'),
        ]);
        self::assertSame(['ok' => true], $out['results'][1]);
        self::assertNull($out['results'][2]);
        self::assertSame(['change:edit-started', 'change:edit-ended', 'ui.focusRow:folder:f1'], self::trace($out));
    }

    public function testCancelOfCreateDoesNotFocus(): void
    {
        $out = $this->scenario([self::call('createFolder'), self::call('cancel')]);
        self::assertSame(['ok' => true], $out['results'][1]);
        self::assertSame(['change:edit-started', 'change:edit-ended'], self::trace($out));
    }

    public function testCancelWithoutSessionReturnsNone(): void
    {
        $out = $this->scenario([self::call('cancel')]);
        self::assertSame(['ok' => false, 'reason' => 'none'], $out['results'][0]);
        self::assertSame([], self::trace($out));
    }

    public function testRenameSessionIsDroppedSilentlyWhenTheFolderIsGone(): void
    {
        $out = $this->scenario([
            self::call('startRename', 'f3'),
            self::modelStep('removeItems', self::items([['type' => 'folder', 'id' => 'f3']])),
            self::call('editing'),
            self::call('commit'),
        ]);
        self::assertNull($out['results'][2]);
        self::assertSame(['ok' => false, 'reason' => 'none'], $out['results'][3]);
        self::assertSame(['change:edit-started'], self::trace($out));
    }

    public function testCreateSessionIsDroppedSilentlyWhenItsParentIsCollapsed(): void
    {
        $out = $this->scenario([
            self::sel('selectOnly', 'folder', 'f2'),
            self::call('createFolder'),
            self::sel('toggleExpanded', 'f1'),
            self::call('editing'),
        ]);
        self::assertNull($out['results'][3]);
        self::assertSame(['selection.reveal:f2', 'change:edit-started'], self::trace($out));
    }

    public function testCreateSessionIsDroppedSilentlyWhenItsParentIsDeleted(): void
    {
        $out = $this->scenario([
            self::sel('selectOnly', 'folder', 'f3'),
            self::call('createFolder'),
            self::modelStep('removeItems', self::items([['type' => 'folder', 'id' => 'f3']])),
            self::call('editing'),
            self::call('input', 'x'),
        ]);
        self::assertNull($out['results'][3]);
        self::assertSame(['ok' => false, 'reason' => 'none'], $out['results'][4]);
        self::assertSame(['selection.reveal:f3', 'change:edit-started'], self::trace($out));
    }

    public function testEditSessionAnnouncesStartAndEndOnly(): void
    {
        $out = $this->scenario(
            [
                self::call('startRename', 'f1'),
                self::call('input', 'Renamed'),
                self::call('commit'),
            ],
            ['routes' => ['PATCH /api/folders/f1/' => [self::ok(self::folderRecord('f1', 'Renamed', null))]]],
        );
        self::assertSame(['edit-started', 'edit-ended'], self::kinds($out));
        self::assertNotContains('edit-changed', self::kinds($out));
    }

    // renameSelected

    public function testRenameSelectedWithNothingSelectedDoesNothing(): void
    {
        $out = $this->scenario([self::call('renameSelected'), self::call('editing')]);
        self::assertSame(['ok' => false, 'reason' => 'none'], $out['results'][0]);
        self::assertNull($out['results'][1]);
        self::assertSame([], self::trace($out));
    }

    public function testRenameSelectedNoteFocusesTheTitle(): void
    {
        $out = $this->scenario([
            self::sel('selectOnly', 'note', 'n1'),
            self::call('renameSelected'),
            self::call('editing'),
        ]);
        self::assertSame(['ok' => true], $out['results'][1]);
        self::assertNull($out['results'][2]);
        self::assertSame(['ui.focusTitle'], self::trace($out));
    }

    public function testRenameSelectedFolderStartsARenameSession(): void
    {
        $out = $this->scenario([
            self::sel('selectOnly', 'folder', 'f1'),
            self::call('renameSelected'),
            self::call('editing'),
        ]);
        self::assertSame(['ok' => true], $out['results'][1]);
        self::assertSame(['mode' => 'rename', 'id' => 'f1', 'parent' => null, 'value' => 'Work'], $out['results'][2]);
        self::assertSame(['change:edit-started'], self::trace($out));
    }

    public function testRenameSelectedWithSeveralItemsDoesNothing(): void
    {
        $out = $this->scenario([
            self::sel('selectOnly', 'folder', 'f1'),
            self::sel('toggle', 'note', 'n1'),
            self::call('renameSelected'),
            self::call('editing'),
        ]);
        self::assertSame(['ok' => false, 'reason' => 'none'], $out['results'][2]);
        self::assertNull($out['results'][3]);
        self::assertSame([], self::trace($out));
    }

    // deleteSelected: nothing, single note

    public function testDeleteSelectedWithNothingSelectedDoesNothing(): void
    {
        $out = $this->scenario([self::call('deleteSelected')]);
        self::assertSame(['ok' => false, 'reason' => 'none'], $out['results'][0]);
        self::assertSame([], self::trace($out));
    }

    public function testDeleteOpenNoteClosesTheDocumentRemovesDraftsAndReloadsTheBin(): void
    {
        $out = $this->scenario(
            [
                self::sel('selectOnly', 'note', 'n1'),
                self::call('deleteSelected'),
            ],
            [
                'routes' => ['DELETE /api/notes/n1/' => [self::ok()]],
                'answers' => [true],
                'doc' => ['current' => ['id' => 'n1', 'binned' => false], 'dirty' => false, 'discardOk' => true],
                'drafts' => ['n1'],
            ],
        );
        self::assertSame(['ok' => true], $out['results'][1]);
        self::assertSame([
            'confirm: ' . self::DELETE_NOTE_PROMPT,
            'DELETE /api/notes/n1/',
            'doc.close',
            'drafts.remove n1',
            'model.removeItems:n1',
            'bin.reload',
            'selection.clear',
        ], self::trace($out));
        self::assertSame([], $out['state']['drafts']);
        self::assertNull($out['state']['doc']);
        self::assertSame([], $out['state']['selection']['selection']);
        self::assertNotContains('n1', array_column($out['state']['notes'], 'id'));
    }

    public function testDeleteClosedNoteLeavesTheOpenDocumentAlone(): void
    {
        $out = $this->scenario(
            [
                self::sel('selectOnly', 'note', 'n2'),
                self::call('deleteSelected'),
            ],
            [
                'routes' => ['DELETE /api/notes/n2/' => [self::ok()]],
                'answers' => [true],
                'doc' => ['current' => ['id' => 'n1', 'binned' => false], 'dirty' => false, 'discardOk' => true],
            ],
        );
        self::assertSame([
            'confirm: Move the note "Second" to the bin?',
            'DELETE /api/notes/n2/',
            'drafts.remove n2',
            'model.removeItems:n2',
            'bin.reload',
            'selection.clear',
        ], self::trace($out));
        self::assertSame('n1', $out['state']['doc']['id']);
    }

    public function testDeleteNoteCancelledChangesNothing(): void
    {
        $out = $this->scenario(
            [self::sel('selectOnly', 'note', 'n1'), self::call('deleteSelected')],
            ['answers' => [false]],
        );
        self::assertSame(['ok' => false, 'reason' => 'cancelled'], $out['results'][1]);
        self::assertSame(['confirm: ' . self::DELETE_NOTE_PROMPT], self::trace($out));
        self::assertCount(3, $out['state']['notes']);
        self::assertSame([['type' => 'note', 'id' => 'n1']], $out['state']['selection']['selection']);
    }

    public function testDeleteNoteFailureReportsWithoutReload(): void
    {
        $out = $this->scenario(
            [self::sel('selectOnly', 'note', 'n1'), self::call('deleteSelected')],
            ['answers' => [true], 'routes' => ['DELETE /api/notes/n1/' => [self::failure(500)]]],
        );
        self::assertSame(['ok' => false, 'reason' => 'failed'], $out['results'][1]);
        self::assertSame([
            'confirm: ' . self::DELETE_NOTE_PROMPT,
            'DELETE /api/notes/n1/',
            'status[error]: Could not delete the note',
        ], self::trace($out));
        self::assertCount(3, $out['state']['notes']);
    }

    public function testDeleteMissingNoteOnlyReloads(): void
    {
        $out = $this->scenario([
            self::sel('selectOnly', 'note', 'n1'),
            self::freeze(true),
            self::modelStep('removeItems', self::items([['type' => 'note', 'id' => 'n1']])),
            self::call('deleteSelected'),
        ], ['answers' => [true]]);
        self::assertSame(['ok' => false, 'reason' => 'missing'], $out['results'][3]);
        self::assertSame(['reload'], self::trace($out));
    }

    public function testDeleteNoteConfirmUsesTheTypeLabel(): void
    {
        $out = $this->scenario(
            [self::sel('selectOnly', 'note', 'n3'), self::call('deleteSelected')],
            ['answers' => [false]],
        );
        self::assertSame(['confirm: Move the feed "Feed" to the bin?'], self::trace($out));
    }

    // deleteSelected: single folder

    public function testDeleteFolderConfirmsWithServerCountsAndForgetsItsNotes(): void
    {
        $out = $this->scenario(
            [self::sel('selectOnly', 'folder', 'f1'), self::call('deleteSelected')],
            [
                'routes' => [
                    'GET /api/folders/f1/' => [self::ok(['folder_count' => 1, 'note_count' => 2])],
                    'DELETE /api/folders/f1/' => [self::ok()],
                ],
                'answers' => [true],
                'doc' => ['current' => ['id' => 'n3', 'binned' => false], 'dirty' => false, 'discardOk' => true],
                'drafts' => ['n2'],
            ],
        );
        self::assertSame(['ok' => true], $out['results'][1]);
        self::assertSame([
            'GET /api/folders/f1/',
            'confirm: ' . self::FOLDER_DELETE_PROMPT,
            'DELETE /api/folders/f1/',
            'doc.close',
            'drafts.remove n2',
            'drafts.remove n3',
            'model.removeItems:f1',
            'bin.reload',
            'selection.clear',
        ], self::trace($out));
        self::assertSame(['n1'], array_column($out['state']['notes'], 'id'));
        self::assertSame(['f3'], array_column($out['state']['folders'], 'id'));
    }

    public function testDeleteEmptyFolderRemovesOnlyTheFolder(): void
    {
        $out = $this->scenario(
            [self::sel('selectOnly', 'folder', 'f3'), self::call('deleteSelected')],
            [
                'routes' => [
                    'GET /api/folders/f3/' => [self::ok(['folder_count' => 0, 'note_count' => 0])],
                    'DELETE /api/folders/f3/' => [self::ok()],
                ],
                'answers' => [true],
            ],
        );
        self::assertSame([
            'GET /api/folders/f3/',
            'confirm: Move the folder "Archive" and everything in it to the bin?'
                . "\n\n0 item(s) and 0 subfolder(s) will be moved.",
            'DELETE /api/folders/f3/',
            'model.removeItems:f3',
            'bin.reload',
            'selection.clear',
        ], self::trace($out));
        self::assertSame(['n1', 'n2', 'n3'], array_column($out['state']['notes'], 'id'));
    }

    public function testDeleteFolderCountFailureReportsWithReload(): void
    {
        $out = $this->scenario(
            [self::sel('selectOnly', 'folder', 'f3'), self::call('deleteSelected')],
            ['routes' => ['GET /api/folders/f3/' => [self::failure(500)]]],
        );
        self::assertSame(['ok' => false, 'reason' => 'failed'], $out['results'][1]);
        self::assertSame([
            'GET /api/folders/f3/',
            'status[error]: Could not delete the folder',
            'reload',
        ], self::trace($out));
    }

    public function testDeleteFolderCancelledAfterCountChangesNothing(): void
    {
        $out = $this->scenario(
            [self::sel('selectOnly', 'folder', 'f3'), self::call('deleteSelected')],
            [
                'routes' => ['GET /api/folders/f3/' => [self::ok(['folder_count' => 0, 'note_count' => 0])]],
                'answers' => [false],
            ],
        );
        self::assertSame(['ok' => false, 'reason' => 'cancelled'], $out['results'][1]);
        self::assertSame(['GET /api/folders/f3/', 'confirm: Move the folder "Archive" and everything in it to the bin?'
            . "\n\n0 item(s) and 0 subfolder(s) will be moved."], self::trace($out));
    }

    public function testDeleteFolderFailureReportsWithoutReload(): void
    {
        $out = $this->scenario(
            [self::sel('selectOnly', 'folder', 'f3'), self::call('deleteSelected')],
            [
                'routes' => [
                    'GET /api/folders/f3/' => [self::ok(['folder_count' => 0, 'note_count' => 0])],
                    'DELETE /api/folders/f3/' => [self::failure(409)],
                ],
                'answers' => [true],
            ],
        );
        self::assertSame(['ok' => false, 'reason' => 'failed'], $out['results'][1]);
        self::assertSame([
            'GET /api/folders/f3/',
            'confirm: Move the folder "Archive" and everything in it to the bin?'
                . "\n\n0 item(s) and 0 subfolder(s) will be moved.",
            'DELETE /api/folders/f3/',
            'status[error]: Could not delete the folder',
        ], self::trace($out));
    }

    public function testDeleteMissingFolderOnlyReloads(): void
    {
        $out = $this->scenario([
            self::sel('selectOnly', 'folder', 'f3'),
            self::freeze(true),
            self::modelStep('removeItems', self::items([['type' => 'folder', 'id' => 'f3']])),
            self::call('deleteSelected'),
        ]);
        self::assertSame(['ok' => false, 'reason' => 'missing'], $out['results'][3]);
        self::assertSame(['reload'], self::trace($out));
    }

    // deleteSelected: several items

    public function testDeleteSeveralItemsConfirmsCountsAndPostsTheTopLevelItems(): void
    {
        $out = $this->scenario(
            [
                self::sel('selectOnly', 'folder', 'f3'),
                self::sel('toggle', 'note', 'n1'),
                self::call('deleteSelected'),
            ],
            [
                'routes' => ['POST /api/delete/' => [self::ok()]],
                'answers' => [true],
                'doc' => ['current' => ['id' => 'n1', 'binned' => false], 'dirty' => false, 'discardOk' => true],
            ],
        );
        self::assertSame(['ok' => true], $out['results'][2]);
        self::assertSame(
            ['items' => [['type' => 'folder', 'id' => 'f3'], ['type' => 'note', 'id' => 'n1']]],
            self::apiCalls($out)[0]['data'],
        );
        self::assertSame([
            'confirm: Move 1 item(s) and 1 folder(s)' . self::SEVERAL_PROMPT,
            'POST /api/delete/',
            'doc.close',
            'drafts.remove n1',
            'model.removeItems:f3,n1',
            'bin.reload',
            'selection.clear',
        ], self::trace($out));
        self::assertSame(['n2', 'n3'], array_column($out['state']['notes'], 'id'));
        self::assertSame(['f1', 'f2'], array_column($out['state']['folders'], 'id'));
    }

    public function testDeleteSeveralItemsWarnsAboutDraftsInScope(): void
    {
        $out = $this->scenario(
            [
                self::sel('selectOnly', 'folder', 'f1'),
                self::sel('toggle', 'note', 'n1'),
                self::call('deleteSelected'),
            ],
            [
                'routes' => ['POST /api/delete/' => [self::ok()]],
                'answers' => [true],
                'drafts' => ['n2'],
            ],
        );
        self::assertSame(['ok' => true], $out['results'][2]);
        self::assertSame(
            'confirm: Move 3 item(s) and 2 folder(s)' . self::SEVERAL_PROMPT . self::WARNING,
            self::trace($out)[0],
        );
        self::assertSame([], $out['state']['drafts']);
    }

    public function testDeleteSeveralItemsWarnsAboutADirtyOpenNoteInScope(): void
    {
        $out = $this->scenario(
            [
                self::sel('selectOnly', 'note', 'n1'),
                self::sel('toggle', 'folder', 'f3'),
                self::call('deleteSelected'),
            ],
            [
                'answers' => [false],
                'doc' => ['current' => ['id' => 'n1', 'binned' => false], 'dirty' => true, 'discardOk' => true],
            ],
        );
        self::assertSame(['ok' => false, 'reason' => 'cancelled'], $out['results'][2]);
        self::assertSame(
            ['confirm: Move 1 item(s) and 1 folder(s)' . self::SEVERAL_PROMPT . self::WARNING],
            self::trace($out),
        );
    }

    public function testDeleteSeveralItemsHasNoWarningForDraftsOutsideTheScope(): void
    {
        $out = $this->scenario(
            [
                self::sel('selectOnly', 'note', 'n1'),
                self::sel('toggle', 'folder', 'f3'),
                self::call('deleteSelected'),
            ],
            ['answers' => [false], 'drafts' => ['n3']],
        );
        self::assertSame(['ok' => false, 'reason' => 'cancelled'], $out['results'][2]);
        self::assertSame(
            ['confirm: Move 1 item(s) and 1 folder(s)' . self::SEVERAL_PROMPT],
            self::trace($out),
        );
        self::assertSame(['n3'], $out['state']['drafts']);
    }

    public function testDeleteSeveralItemsFailureReportsWithReload(): void
    {
        $out = $this->scenario(
            [
                self::sel('selectOnly', 'folder', 'f3'),
                self::sel('toggle', 'note', 'n1'),
                self::call('deleteSelected'),
            ],
            [
                'routes' => ['POST /api/delete/' => [self::failure(500)]],
                'answers' => [true],
            ],
        );
        self::assertSame(['ok' => false, 'reason' => 'failed'], $out['results'][2]);
        self::assertSame([
            'confirm: Move 1 item(s) and 1 folder(s)' . self::SEVERAL_PROMPT,
            'POST /api/delete/',
            'status[error]: Could not delete the selected items',
            'reload',
        ], self::trace($out));
        self::assertCount(3, $out['state']['notes']);
        self::assertCount(3, $out['state']['folders']);
    }

    // move

    public function testMoveRefusedByCanDropChangesNothing(): void
    {
        $out = $this->scenario([
            self::call('move', self::items([['type' => 'folder', 'id' => 'f1']]), 'f2'),
        ]);
        self::assertSame(['ok' => false, 'reason' => 'refused'], $out['results'][0]);
        self::assertSame([], self::trace($out));
    }

    public function testMoveOfNoItemsDoesNothing(): void
    {
        $out = $this->scenario([self::call('move', [], 'f3')]);
        self::assertSame(['ok' => false, 'reason' => 'empty'], $out['results'][0]);
        self::assertSame([], self::trace($out));
    }

    public function testMoveIntoFolderUpdatesTheModelAndRevealsTheTarget(): void
    {
        $out = $this->scenario(
            [self::call('move', self::items([['type' => 'note', 'id' => 'n1']]), 'f3')],
            ['routes' => ['POST /api/move/' => [self::ok()]]],
        );
        self::assertSame(['ok' => true], $out['results'][0]);
        self::assertSame(
            ['items' => [['type' => 'note', 'id' => 'n1']], 'target' => 'f3'],
            self::apiCalls($out)[0]['data'],
        );
        self::assertSame(['POST /api/move/', 'model.moveItems:n1->f3', 'selection.reveal:f3'], self::trace($out));
        self::assertSame('f3', $out['state']['notes'][0]['folder']);
        self::assertContains('f3', $out['state']['selection']['expanded']);
    }

    public function testMoveToTopLevelDoesNotReveal(): void
    {
        $out = $this->scenario(
            [self::call('move', self::items([['type' => 'folder', 'id' => 'f2']]), null)],
            ['routes' => ['POST /api/move/' => [self::ok()]]],
        );
        self::assertSame(['ok' => true], $out['results'][0]);
        self::assertSame(['POST /api/move/', 'model.moveItems:f2->root'], self::trace($out));
        self::assertNull(self::folder($out, 'f2')['parent']);
    }

    public function testMoveFailureReportsWithReloadAndKeepsTheModel(): void
    {
        $out = $this->scenario(
            [self::call('move', self::items([['type' => 'note', 'id' => 'n1']]), 'f3')],
            ['routes' => ['POST /api/move/' => [self::failure(500)]]],
        );
        self::assertSame(['ok' => false, 'reason' => 'failed'], $out['results'][0]);
        self::assertSame(['POST /api/move/', 'status[error]: Could not move the selected items', 'reload'], self::trace($out));
        self::assertNull($out['state']['notes'][0]['folder']);
    }

    public function testMoveOfItemsTheModelDoesNotKnowChangesNothingInTheModel(): void
    {
        $before = self::notes();
        $out = $this->scenario(
            [self::call('move', self::items([['type' => 'note', 'id' => 'zzz']]), 'f3')],
            ['routes' => ['POST /api/move/' => [self::ok()]]],
        );
        self::assertSame(['ok' => true], $out['results'][0]);
        self::assertSame($before, $out['state']['notes']);
    }

    // restore

    public function testRestoreNotFoundReportsWithReload(): void
    {
        $out = $this->scenario(
            [self::call('restore', 'note', 'n9')],
            ['routes' => ['POST /api/bin/restore/' => [self::failure(404, 'Not found')]]],
        );
        self::assertSame(['ok' => false, 'reason' => 'not-found'], $out['results'][0]);
        self::assertSame(['type' => 'note', 'id' => 'n9'], self::apiCalls($out)[0]['data']);
        self::assertSame([
            'POST /api/bin/restore/',
            'status[error]: Item not found in the bin',
            'reload',
        ], self::trace($out));
    }

    public function testRestoreOtherFailureReportsWithReload(): void
    {
        $out = $this->scenario(
            [self::call('restore', 'folder', 'f4')],
            ['routes' => ['POST /api/bin/restore/' => [self::failure(500)]]],
        );
        self::assertSame(['ok' => false, 'reason' => 'failed'], $out['results'][0]);
        self::assertSame(['POST /api/bin/restore/', 'status[error]: Could not restore', 'reload'], self::trace($out));
    }

    public function testRestoreSelectsTheRestoredNoteInItsFolder(): void
    {
        $out = $this->scenario(
            [self::call('restore', 'note', 'n9')],
            [
                'routes' => ['POST /api/bin/restore/' => [self::ok()]],
                'serverTree' => self::serverTree([self::noteRecord('n9', 'Old', 'f1')]),
            ],
        );
        self::assertSame(['ok' => true], $out['results'][0]);
        self::assertSame([
            'POST /api/bin/restore/',
            'reload',
            'selection.reveal:f1',
            'selection.selectOnly:note:n9',
            'status: Restored',
        ], self::trace($out));
    }

    public function testRestoreSelectsTheRestoredFolderAtTheRoot(): void
    {
        $out = $this->scenario(
            [self::call('restore', 'folder', 'f4')],
            [
                'routes' => ['POST /api/bin/restore/' => [self::ok()]],
                'serverTree' => self::serverTree([], [self::folderRecord('f4', 'Old', null)]),
            ],
        );
        self::assertSame(['ok' => true], $out['results'][0]);
        self::assertSame(['POST /api/bin/restore/', 'reload', 'selection.selectOnly:folder:f4', 'status: Restored'], self::trace($out));
    }

    public function testRestoreReopensTheBinnedOpenNoteLive(): void
    {
        $out = $this->scenario(
            [self::call('restore', 'note', 'b1')],
            [
                'routes' => ['POST /api/bin/restore/' => [self::ok()]],
                'serverTree' => self::serverTree([self::noteRecord('b1', 'Gone', null)]),
                'doc' => ['current' => ['id' => 'b1', 'binned' => true], 'dirty' => false, 'discardOk' => true],
            ],
        );
        self::assertSame(['ok' => true], $out['results'][0]);
        self::assertSame(['POST /api/bin/restore/', 'reload', 'doc.open b1 replace', 'status: Restored'], self::trace($out));
        self::assertSame([], $out['state']['selection']['selection']);
    }

    public function testRestoreOfAnotherItemLeavesTheBinnedOpenNoteAloneWhenItStaysBinned(): void
    {
        $out = $this->scenario(
            [self::call('restore', 'note', 'n9')],
            [
                'routes' => ['POST /api/bin/restore/' => [self::ok()]],
                'serverTree' => self::serverTree([self::noteRecord('n9', 'Old', null)]),
                'doc' => ['current' => ['id' => 'b1', 'binned' => true], 'dirty' => false, 'discardOk' => true],
            ],
        );
        self::assertSame(['POST /api/bin/restore/', 'reload', 'selection.selectOnly:note:n9', 'status: Restored'], self::trace($out));
    }

    public function testRestoreDoesNotReopenALiveOpenNote(): void
    {
        $out = $this->scenario(
            [self::call('restore', 'note', 'n9')],
            [
                'routes' => ['POST /api/bin/restore/' => [self::ok()]],
                'serverTree' => self::serverTree([self::noteRecord('n9', 'Old', null)]),
                'doc' => ['current' => ['id' => 'n1', 'binned' => false], 'dirty' => false, 'discardOk' => true],
            ],
        );
        self::assertSame(['POST /api/bin/restore/', 'reload', 'selection.selectOnly:note:n9', 'status: Restored'], self::trace($out));
    }

    // emptyBin

    public function testEmptyBinWithNothingInTheBinDoesNothing(): void
    {
        $out = $this->scenario([self::call('emptyBin')], ['bin' => 0, 'answers' => [true]]);
        self::assertSame(['ok' => false, 'reason' => 'empty'], $out['results'][0]);
        self::assertSame([], self::trace($out));
    }

    public function testEmptyBinCancelledChangesNothing(): void
    {
        $out = $this->scenario([self::call('emptyBin')], ['bin' => 3, 'answers' => [false]]);
        self::assertSame(['ok' => false, 'reason' => 'cancelled'], $out['results'][0]);
        self::assertSame(['confirm: ' . self::EMPTY_BIN_PROMPT], self::trace($out));
    }

    public function testEmptyBinFailureReportsWithoutReload(): void
    {
        $out = $this->scenario(
            [self::call('emptyBin')],
            ['bin' => 3, 'answers' => [true], 'routes' => ['DELETE /api/bin/' => [self::failure(500)]]],
        );
        self::assertSame(['ok' => false, 'reason' => 'failed'], $out['results'][0]);
        self::assertSame([
            'confirm: ' . self::EMPTY_BIN_PROMPT,
            'DELETE /api/bin/',
            'status[error]: Could not empty the bin',
        ], self::trace($out));
    }

    public function testEmptyBinSuccessReloadsTheBinAndReports(): void
    {
        $out = $this->scenario(
            [self::call('emptyBin')],
            ['bin' => 3, 'answers' => [true], 'routes' => ['DELETE /api/bin/' => [self::ok()]]],
        );
        self::assertSame(['ok' => true], $out['results'][0]);
        self::assertSame([
            'confirm: ' . self::EMPTY_BIN_PROMPT,
            'DELETE /api/bin/',
            'bin.reload',
            'status: Bin emptied',
        ], self::trace($out));
    }

    public function testEmptyBinClosesABinnedOpenDocument(): void
    {
        $out = $this->scenario(
            [self::call('emptyBin')],
            [
                'bin' => 3,
                'answers' => [true],
                'routes' => ['DELETE /api/bin/' => [self::ok()]],
                'doc' => ['current' => ['id' => 'b1', 'binned' => true], 'dirty' => false, 'discardOk' => true],
            ],
        );
        self::assertSame([
            'confirm: ' . self::EMPTY_BIN_PROMPT,
            'DELETE /api/bin/',
            'doc.close',
            'bin.reload',
            'status: Bin emptied',
        ], self::trace($out));
        self::assertNull($out['state']['doc']);
    }

    public function testEmptyBinKeepsALiveOpenDocument(): void
    {
        $out = $this->scenario(
            [self::call('emptyBin')],
            [
                'bin' => 3,
                'answers' => [true],
                'routes' => ['DELETE /api/bin/' => [self::ok()]],
                'doc' => ['current' => ['id' => 'n1', 'binned' => false], 'dirty' => false, 'discardOk' => true],
            ],
        );
        self::assertSame(['confirm: ' . self::EMPTY_BIN_PROMPT, 'DELETE /api/bin/', 'bin.reload', 'status: Bin emptied'], self::trace($out));
        self::assertSame('n1', $out['state']['doc']['id']);
    }
}
