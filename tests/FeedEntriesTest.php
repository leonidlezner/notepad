<?php

declare(strict_types=1);

namespace Notebook\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Contract of the pure module public/static/notes/js/feed-entries.js: createFeedEntries({ firstLink, fetchPreview,
 * newId, now, onChange }). The module imports only ./youtube.js. Everything else comes through the ports.
 *
 * Ports (the driver supplies them):
 *   firstLink(text) -> first http(s) link or null (the driver: first match of /https?:\/\/\S+/i).
 *   fetchPreview(url) -> Promise of a preview object or null. A null answer means a failed preview. A request is
 *     recorded in the request log; the scenario answers it in order (see steps).
 *   newId() -> 'e1', 'e2', ... (one counter for the whole run).
 *   now() -> ISO string of the fake clock, e.g. '2026-05-28T20:26:40.000Z' (toISOString, milliseconds).
 *   onChange({ kind }) -> recorded as the change list, in order.
 *
 * Contract where the brief leaves room (the implementation follows these):
 *   Queries: entries() -> the entry list (newest first); editing() -> { id, draft } or null; busy() -> 'posting'
 *     | 'updating' | null; readOnly() -> bool; serialize() -> string.
 *   load(value): throws (the same messages as today: a JSON.parse SyntaxError for invalid JSON, 'not a feed' for a
 *     wrong type, a non-array entries or the JSON null). Throws before anything changes. Returns nothing.
 *     Resets the session, busy and the stale guard; keeps readOnly.
 *   post(text): async. Returns { ok: true } or { ok: false, reason: 'readonly' | 'busy' | 'empty' | 'stale' }.
 *     Checks in this order: readonly, busy, empty after trim. Id and created_at are taken only when the entry is
 *     created (after the preview answer), so a stale post takes none.
 *   startEdit(id): returns { ok: true } or { ok: false, reason: 'readonly' | 'none' }. Starting a session while
 *     another one is open replaces it.
 *   input(value): stores the raw draft silently (trimmed only by applyEdit). No session -> nothing.
 *   stopEdit(): ends the session; silent when there is none. Returns nothing.
 *   applyEdit(): async. Returns { ok: true } or { ok: false, reason: 'busy' | 'none' | 'empty' | 'unchanged' |
 *     'stale' }. Checks in this order: busy, no session or entry gone ('none'), empty draft, unchanged text
 *     (ends the session, emits 'editing' only). Applies no readonly check (today's behavior).
 *   remove(id): returns { ok: true } or { ok: false, reason: 'readonly' | 'none' }. Clears the session when it removes
 *     the edited entry. No confirm (the view asks first).
 *   setReadOnly(bool): stores the flag, emits nothing (the view re-renders itself).
 *
 * onChange kinds, per operation (the order inside one operation is the order listed):
 *   load: 'entries'; then 'editing' only when a session was open; then 'busy' only when busy changed. Never 'document'.
 *   startEdit: 'editing' (on success). input: nothing. stopEdit: 'editing' only when a session was open.
 *   post: no link or YouTube link: 'entries', 'document'. Normal link: 'busy' (posting), then after the answer
 *     'busy' (cleared), then 'entries', 'document'. A stale answer emits nothing after the load's own kinds.
 *   applyEdit: a fetch emits 'busy' (updating) and 'busy' (cleared, once the answer is in, before the stale check).
 *     A change emits 'entries', 'editing' (the session ends), 'document'. Unchanged emits 'editing' only.
 *   remove: 'entries', 'editing' (only when it removed the edited entry), 'document'. None when refused.
 *   'document' is emitted exactly where the view calls host.onChange() today: post that adds an entry, applyEdit
 *     that changes an entry, remove that removes one.
 *
 * Entry shape: { id, text, created_at, updated_at?, preview? }. updated_at appears only after an edit, preview only
 * when a preview is stored. load keeps updated_at only when truthy (as a string) and preview only when an object
 * (passed through unchecked). Both keys are dropped when they do not match.
 *
 * Scenario (JSON to the driver stdin):
 *   clock: epoch ms of the fake clock (advanced by advance steps).
 *   previews: list of fetchPreview answers in request order; the last one repeats. An answer is { value?, defer? }:
 *     value (absent: a default preview { url, title: 'Preview of <url>' }; null: a failed preview), defer (held until
 *     a resolve step). Without a list every fetch gets the default preview.
 *   steps: list, each one of
 *     {call, args, name?}  calls a module method. With name, the promise is stored (for await); the result is null.
 *     {await: name}        awaits a stored promise.
 *     {resolve: index, value?}  answers the deferred fetch with that index in the request log. value overrides the
 *                          scripted answer (null is a failed preview).
 *     {advance: ms}        moves the fake clock.
 * Output: {results (one per step; an error is {error: message}), changes (onChange payloads in order), state:
 *   {entries, editing, busy, readOnly, serialize, requests (urls of the fetchPreview calls in order)}}.
 *
 * Fixtures: the module starts empty; every scenario loads its own feed.
 */
final class FeedEntriesTest extends TestCase
{
    private const MODULE = __DIR__ . '/../public/static/notes/js/feed-entries.js';

    private const CLOCK = 1780000000000;

    private const DRIVER = <<<'JS'
    import * as mod from '__MODULE__';
    let input = '';
    process.stdin.setEncoding('utf8');
    process.stdin.on('data', (d) => { input += d; });
    process.stdin.on('end', async () => {
      const scenario = JSON.parse(input);
      const plain = (value) => (value === undefined ? null : JSON.parse(JSON.stringify(value)));
      const flush = async () => { for (let i = 0; i < 5; i++) await new Promise((r) => setImmediate(r)); };
      const firstLinkOf = (text) => { const m = /https?:\/\/\S+/i.exec(text); return m ? m[0] : null; };
      const defaultPreview = (url) => ({ url, title: 'Preview of ' + url });

      let clock = scenario.clock;
      let ids = 0;
      const changes = [];
      const requests = [];
      const scripted = [...(scenario.previews || [])];

      const ports = {
        firstLink: (text) => firstLinkOf(text),
        fetchPreview: (url) => {
          const answer = scripted.length ? scripted[Math.min(requests.length, scripted.length - 1)] : {};
          const request = { url, resolve: null };
          requests.push(request);
          const valueOf = (override) => {
            if ('value' in override) return override.value;
            if ('value' in answer) return answer.value;
            return defaultPreview(url);
          };
          if (answer.defer) {
            return new Promise((resolve) => { request.resolve = (override) => resolve(plain(valueOf(override))); });
          }
          return Promise.resolve(plain(valueOf({})));
        },
        newId: () => 'e' + (++ids),
        now: () => new Date(clock).toISOString(),
        onChange: (change) => { changes.push(plain(change)); },
      };

      const feed = mod.createFeedEntries(ports);
      const pending = {};
      const results = [];
      for (const step of scenario.steps) {
        try {
          if (step.call) {
            const value = feed[step.call](...(step.args || []));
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
            requests[step.resolve].resolve(step);
            await flush();
            results.push(null);
          } else if (step.advance !== undefined) {
            clock += step.advance;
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
          entries: plain(feed.entries()),
          editing: plain(feed.editing()),
          busy: plain(feed.busy()),
          readOnly: feed.readOnly(),
          serialize: feed.serialize(),
          requests: requests.map((r) => r.url),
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

    private static function resolve(int $index): array
    {
        return ['resolve' => $index];
    }

    private static function resolveWith(int $index, mixed $value): array
    {
        return ['resolve' => $index, 'value' => $value];
    }

    private static function advance(int $ms): array
    {
        return ['advance' => $ms];
    }

    /** A fetchPreview answer that is held until a resolve step. */
    private static function deferred(): array
    {
        return ['defer' => true];
    }

    /** A fetchPreview answer with a fixed value (null: a failed preview). */
    private static function answer(mixed $value): array
    {
        return ['value' => $value];
    }

    /** @param list<array<string, mixed>> $entries */
    private static function feed(array $entries): string
    {
        return json_encode(['type' => 'feed', 'entries' => $entries], JSON_THROW_ON_ERROR);
    }

    /**
     * Runs the steps on a fresh module instance.
     *
     * @param list<array<string, mixed>> $steps
     * @param list<array<string, mixed>> $previews
     * @return array{results: list<mixed>, changes: list<array<string, mixed>>, state: array<string, mixed>}
     */
    private function scenario(array $steps, array $previews = []): array
    {
        if (!self::nodeAvailable()) {
            self::markTestSkipped('node is not installed');
        }
        $scenario = [
            'clock' => self::CLOCK,
            'previews' => $previews,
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

    /** ISO string of the fake clock plus whole seconds, in the form now() returns. */
    private static function iso(int $seconds = 0): string
    {
        return gmdate('Y-m-d\TH:i:s', intdiv(self::CLOCK, 1000) + $seconds) . '.000Z';
    }

    private const T0 = '2026-05-01T08:00:00Z';

    private const URL_A = 'https://a.test/x';

    // load

    public function testLoadEmptyStringIsEmptyFeed(): void
    {
        $out = $this->scenario([
            self::call('load', ''),
            self::call('entries'),
            self::call('serialize'),
        ]);
        self::assertNull($out['results'][0]);
        self::assertSame([], $out['results'][1]);
        self::assertSame('', $out['results'][2]);
        self::assertSame([], $out['state']['entries']);
        self::assertSame(['entries'], self::kinds($out));
    }

    public function testLoadKeepsEntriesWithTheirFields(): void
    {
        $out = $this->scenario([
            self::call('load', self::feed([
                ['id' => 'a', 'text' => 'first', 'created_at' => '2026-05-01T08:00:00Z'],
                ['id' => 'b', 'text' => 'second', 'created_at' => '2026-05-02T08:00:00Z'],
            ])),
        ]);
        self::assertSame([
            ['id' => 'a', 'text' => 'first', 'created_at' => '2026-05-01T08:00:00Z'],
            ['id' => 'b', 'text' => 'second', 'created_at' => '2026-05-02T08:00:00Z'],
        ], $out['state']['entries']);
        self::assertNull($out['state']['editing']);
        self::assertNull($out['state']['busy']);
        self::assertSame(['entries'], self::kinds($out));
    }

    public function testLoadRejectsWrongTypeOrNonArrayEntriesAndChangesNothing(): void
    {
        $out = $this->scenario([
            self::call('load', self::feed([['id' => 'a', 'text' => 'kept']])),
            self::call('load', '{"type":"note","entries":[]}'),
            self::call('load', '{"type":"feed"}'),
            self::call('load', 'null'),
            self::call('load', '{"type":"feed","entries":"x"}'),
            self::call('load', '{"type":"feed","entries":{}}'),
        ]);
        foreach ([1, 2, 3, 4, 5] as $index) {
            self::assertSame(['error' => 'not a feed'], $out['results'][$index], "step $index");
        }
        self::assertSame(['id' => 'a', 'text' => 'kept', 'created_at' => ''], $out['state']['entries'][0]);
        self::assertCount(1, $out['state']['entries']);
        self::assertSame(['entries'], self::kinds($out));
    }

    public function testLoadInvalidJsonThrowsAndKeepsThePreviousFeed(): void
    {
        $out = $this->scenario([
            self::call('load', self::feed([['id' => 'a', 'text' => 'kept']])),
            self::call('load', '{"type":'),
        ]);
        self::assertArrayHasKey('error', $out['results'][1]);
        self::assertNotSame('', $out['results'][1]['error']);
        self::assertSame('kept', $out['state']['entries'][0]['text']);
        self::assertSame(['entries'], self::kinds($out));
    }

    public function testLoadDropsEntriesWithoutStringText(): void
    {
        $out = $this->scenario([
            self::call('load', '{"type":"feed","entries":[{"id":"a","text":"ok"},{"id":"b"},{"id":"c","text":5},null,7,{"id":"d","text":null}]}'),
        ]);
        self::assertSame([['id' => 'a', 'text' => 'ok', 'created_at' => '']], $out['state']['entries']);
    }

    public function testLoadCoercesIdAndCreatedAtToStrings(): void
    {
        $out = $this->scenario([
            self::call('load', '{"type":"feed","entries":[{"id":42,"text":"n","created_at":5},{"id":"x","text":"m","created_at":null}]}'),
        ]);
        self::assertSame([
            ['id' => '42', 'text' => 'n', 'created_at' => '5'],
            ['id' => 'x', 'text' => 'm', 'created_at' => ''],
        ], $out['state']['entries']);
    }

    public function testLoadGeneratesIdOnlyWhenMissingOrNull(): void
    {
        $out = $this->scenario([
            self::call('load', '{"type":"feed","entries":[{"text":"a"},{"id":null,"text":"b"},{"id":0,"text":"c"}]}'),
            self::call('post', 'new'),
            self::call('entries'),
        ]);
        // load used exactly e1 and e2 (the id 0 is kept), so the post takes e3
        self::assertSame(['e3', 'e1', 'e2', '0'], array_column($out['state']['entries'], 'id'));
    }

    public function testLoadKeepsUpdatedAtOnlyWhenTruthy(): void
    {
        $out = $this->scenario([
            self::call('load', '{"type":"feed","entries":['
                . '{"id":"a","text":"x","created_at":"c","updated_at":"2026-05-03T00:00:00Z"},'
                . '{"id":"b","text":"y","updated_at":""},'
                . '{"id":"c","text":"z","updated_at":0},'
                . '{"id":"d","text":"w","updated_at":12}]}'),
        ]);
        $byId = array_column($out['state']['entries'], null, 'id');
        self::assertSame('2026-05-03T00:00:00Z', $byId['a']['updated_at']);
        self::assertArrayNotHasKey('updated_at', $byId['b']);
        self::assertArrayNotHasKey('updated_at', $byId['c']);
        self::assertSame('12', $byId['d']['updated_at']);
    }

    public function testLoadKeepsPreviewOnlyWhenAnObjectAndPassesItThrough(): void
    {
        $out = $this->scenario([
            self::call('load', '{"type":"feed","entries":['
                . '{"id":"a","text":"x","created_at":"c","preview":{"url":"not a url","title":""}},'
                . '{"id":"b","text":"y","created_at":"c","preview":"text"},'
                . '{"id":"c","text":"z","created_at":"c","preview":null}]}'),
        ]);
        $byId = array_column($out['state']['entries'], null, 'id');
        self::assertSame(['url' => 'not a url', 'title' => ''], $byId['a']['preview']);
        self::assertArrayNotHasKey('preview', $byId['b']);
        self::assertArrayNotHasKey('preview', $byId['c']);
    }

    public function testLoadDropsUnknownFields(): void
    {
        $out = $this->scenario([
            self::call('load', '{"type":"feed","entries":[{"id":"a","text":"x","created_at":"c","foo":"bar"}]}'),
        ]);
        self::assertSame(['id', 'text', 'created_at'], array_keys($out['state']['entries'][0]));
    }

    public function testLoadResetsEditingSessionAndKeepsReadOnly(): void
    {
        $out = $this->scenario([
            self::call('load', self::feed([['id' => 'a', 'text' => 'one', 'created_at' => self::T0]])),
            self::call('startEdit', 'a'),
            self::call('load', self::feed([['id' => 'b', 'text' => 'two', 'created_at' => self::T0]])),
            self::call('setReadOnly', true),
            self::call('load', ''),
            self::call('readOnly'),
        ]);
        self::assertNull($out['state']['editing']);
        self::assertTrue($out['results'][5]);
        self::assertSame(['entries', 'editing', 'entries', 'editing', 'entries'], self::kinds($out));
    }

    // serialize

    public function testSerializeEmptyListIsEmptyString(): void
    {
        $out = $this->scenario([
            self::call('load', self::feed([['id' => 'a', 'text' => 'x', 'created_at' => self::T0]])),
            self::call('remove', 'a'),
            self::call('serialize'),
        ]);
        self::assertSame('', $out['results'][2]);
        self::assertSame('', $out['state']['serialize']);
    }

    public function testSerializeWritesTheExactFeedJson(): void
    {
        $out = $this->scenario([
            self::call('load', '{"type":"feed","entries":[{"id":"a","text":"hi","created_at":"2026-05-01T08:00:00Z","updated_at":"2026-05-02T08:00:00Z","preview":{"url":"https://a.test/x","title":"T"}}]}'),
            self::call('serialize'),
        ]);
        self::assertSame(
            '{"type":"feed","version":1,"entries":[{"id":"a","text":"hi","created_at":"2026-05-01T08:00:00Z",'
            . '"updated_at":"2026-05-02T08:00:00Z","preview":{"url":"https://a.test/x","title":"T"}}]}',
            $out['results'][1],
        );
    }

    // post

    public function testPostWhileReadOnlyIsRefused(): void
    {
        $out = $this->scenario([
            self::call('load', ''),
            self::call('setReadOnly', true),
            self::call('post', 'hi'),
        ]);
        self::assertSame(['ok' => false, 'reason' => 'readonly'], $out['results'][2]);
        self::assertSame([], $out['state']['entries']);
        self::assertSame([], $out['state']['requests']);
        self::assertSame(['entries'], self::kinds($out));
    }

    public function testPostEmptyOrWhitespaceOnlyIsRefused(): void
    {
        $out = $this->scenario([
            self::call('load', ''),
            self::call('post', ''),
            self::call('post', " \n\t "),
        ]);
        self::assertSame(['ok' => false, 'reason' => 'empty'], $out['results'][1]);
        self::assertSame(['ok' => false, 'reason' => 'empty'], $out['results'][2]);
        self::assertSame([], $out['state']['entries']);
        self::assertSame(['entries'], self::kinds($out));
    }

    public function testPostTrimsTheText(): void
    {
        $out = $this->scenario([
            self::call('load', ''),
            self::call('post', "  hi there \n"),
        ]);
        self::assertSame(['ok' => true], $out['results'][1]);
        self::assertSame('hi there', $out['state']['entries'][0]['text']);
    }

    public function testPostLimitsTheTextTo2000AfterTheTrim(): void
    {
        $out = $this->scenario([
            self::call('load', ''),
            self::call('post', '   ' . str_repeat('a', 2100)),
        ]);
        self::assertSame(str_repeat('a', 2000), $out['state']['entries'][0]['text']);
    }

    public function testPostAddsNewestFirst(): void
    {
        $out = $this->scenario([
            self::call('load', ''),
            self::call('post', 'one'),
            self::call('post', 'two'),
        ]);
        self::assertSame(['two', 'one'], array_column($out['state']['entries'], 'text'));
        self::assertSame(['entries', 'entries', 'document', 'entries', 'document'], self::kinds($out));
    }

    public function testPostTakesIdAndTimestampFromThePorts(): void
    {
        $out = $this->scenario([
            self::call('load', ''),
            self::call('post', 'first'),
            self::advance(5000),
            self::call('post', 'second'),
        ]);
        self::assertSame('e2', $out['state']['entries'][0]['id']);
        self::assertSame(self::iso(5), $out['state']['entries'][0]['created_at']);
        self::assertSame('e1', $out['state']['entries'][1]['id']);
        self::assertSame(self::iso(0), $out['state']['entries'][1]['created_at']);
    }

    public function testPostWithoutLinkDoesNotFetch(): void
    {
        $out = $this->scenario([
            self::call('load', ''),
            self::call('post', 'plain text'),
        ]);
        self::assertSame([], $out['state']['requests']);
        self::assertArrayNotHasKey('preview', $out['state']['entries'][0]);
        self::assertSame(['entries', 'entries', 'document'], self::kinds($out));
    }

    public function testPostYoutubeLinkDoesNotFetchAndStoresNoPreview(): void
    {
        $out = $this->scenario([
            self::call('load', ''),
            self::call('post', 'watch https://youtu.be/dQw4w9WgXcQ'),
        ]);
        self::assertSame([], $out['state']['requests']);
        self::assertArrayNotHasKey('preview', $out['state']['entries'][0]);
        self::assertNull($out['state']['busy']);
        self::assertSame(['entries', 'entries', 'document'], self::kinds($out));
    }

    public function testPostWithLinkStoresThePreview(): void
    {
        $out = $this->scenario([
            self::call('load', ''),
            self::call('post', 'see ' . self::URL_A),
        ]);
        self::assertSame(['ok' => true], $out['results'][1]);
        self::assertSame([self::URL_A], $out['state']['requests']);
        self::assertSame(
            ['id' => 'e1', 'text' => 'see ' . self::URL_A, 'created_at' => self::iso(0), 'preview' => ['url' => self::URL_A, 'title' => 'Preview of ' . self::URL_A]],
            $out['state']['entries'][0],
        );
        self::assertNull($out['state']['busy']);
        self::assertSame(['entries', 'busy', 'busy', 'entries', 'document'], self::kinds($out));
    }

    public function testPostShowsPostingWhileFetchingAndRefusesAnotherPost(): void
    {
        $out = $this->scenario([
            self::call('load', ''),
            self::named('p', 'post', 'see ' . self::URL_A),
            self::call('busy'),
            self::call('entries'),
            self::call('post', 'another'),
            self::call('editing'),
            self::resolve(0),
            self::await('p'),
            self::call('busy'),
        ], [self::deferred()]);
        self::assertSame('posting', $out['results'][2]);
        self::assertSame([], $out['results'][3]);
        self::assertSame(['ok' => false, 'reason' => 'busy'], $out['results'][4]);
        self::assertSame(['ok' => true], $out['results'][7]);
        self::assertNull($out['results'][8]);
        self::assertCount(1, $out['state']['entries']);
        self::assertSame('see ' . self::URL_A, $out['state']['entries'][0]['text']);
        self::assertSame(['entries', 'busy', 'busy', 'entries', 'document'], self::kinds($out));
    }

    public function testFailedPreviewStillPostsWithoutPreview(): void
    {
        $out = $this->scenario([
            self::call('load', ''),
            self::call('post', 'see ' . self::URL_A),
        ], [self::answer(null)]);
        self::assertSame(['ok' => true], $out['results'][1]);
        self::assertArrayNotHasKey('preview', $out['state']['entries'][0]);
        self::assertSame(['entries', 'busy', 'busy', 'entries', 'document'], self::kinds($out));
    }

    public function testLoadDuringThePostFetchMakesItStaleAndDropsTheEntry(): void
    {
        $out = $this->scenario([
            self::call('load', ''),
            self::named('p', 'post', 'see ' . self::URL_A),
            self::call('load', self::feed([['id' => 'old', 'text' => 'old', 'created_at' => self::T0]])),
            self::resolve(0),
            self::await('p'),
            self::call('busy'),
        ], [self::deferred()]);
        self::assertSame(['ok' => false, 'reason' => 'stale'], $out['results'][4]);
        self::assertNull($out['results'][5]);
        self::assertSame([['id' => 'old', 'text' => 'old', 'created_at' => self::T0]], $out['state']['entries']);
        self::assertSame(['entries', 'busy', 'entries', 'busy'], self::kinds($out));
    }

    // Edit session

    public function testStartEditOfUnknownIdDoesNothing(): void
    {
        $out = $this->scenario([
            self::call('load', self::feed([['id' => 'a', 'text' => 'x', 'created_at' => self::T0]])),
            self::call('startEdit', 'zzz'),
        ]);
        self::assertSame(['ok' => false, 'reason' => 'none'], $out['results'][1]);
        self::assertNull($out['state']['editing']);
        self::assertSame(['entries'], self::kinds($out));
    }

    public function testStartEditWhileReadOnlyDoesNothing(): void
    {
        $out = $this->scenario([
            self::call('load', self::feed([['id' => 'a', 'text' => 'x', 'created_at' => self::T0]])),
            self::call('setReadOnly', true),
            self::call('startEdit', 'a'),
        ]);
        self::assertSame(['ok' => false, 'reason' => 'readonly'], $out['results'][2]);
        self::assertNull($out['state']['editing']);
        self::assertSame(['entries'], self::kinds($out));
    }

    public function testStartEditStoresTheEntryTextAsDraft(): void
    {
        $out = $this->scenario([
            self::call('load', self::feed([['id' => 'a', 'text' => 'hello', 'created_at' => self::T0]])),
            self::call('startEdit', 'a'),
        ]);
        self::assertSame(['ok' => true], $out['results'][1]);
        self::assertSame(['id' => 'a', 'draft' => 'hello'], $out['state']['editing']);
        self::assertSame(['entries', 'editing'], self::kinds($out));
    }

    public function testInputStoresTheDraftSilently(): void
    {
        $out = $this->scenario([
            self::call('load', self::feed([['id' => 'a', 'text' => 'hello', 'created_at' => self::T0]])),
            self::call('input', 'ignored'),
            self::call('startEdit', 'a'),
            self::call('input', 'changed'),
        ]);
        self::assertSame(['id' => 'a', 'draft' => 'changed'], $out['state']['editing']);
        self::assertSame(['entries', 'editing'], self::kinds($out));
    }

    public function testStopEditEndsTheSessionAndIsSilentWithoutOne(): void
    {
        $out = $this->scenario([
            self::call('load', self::feed([['id' => 'a', 'text' => 'hello', 'created_at' => self::T0]])),
            self::call('stopEdit'),
            self::call('startEdit', 'a'),
            self::call('stopEdit'),
        ]);
        self::assertNull($out['state']['editing']);
        self::assertSame(['entries', 'editing', 'editing'], self::kinds($out));
    }

    public function testStartingAnotherEditReplacesTheSession(): void
    {
        $out = $this->scenario([
            self::call('load', self::feed([
                ['id' => 'a', 'text' => 'first', 'created_at' => self::T0],
                ['id' => 'b', 'text' => 'second', 'created_at' => self::T0],
            ])),
            self::call('startEdit', 'a'),
            self::call('input', 'typed in a'),
            self::call('startEdit', 'b'),
        ]);
        self::assertSame(['id' => 'b', 'draft' => 'second'], $out['state']['editing']);
        self::assertSame(['entries', 'editing', 'editing'], self::kinds($out));
    }

    // applyEdit

    public function testApplyEditWhileBusyIsRefused(): void
    {
        $out = $this->scenario([
            self::call('load', self::feed([['id' => 'a', 'text' => 'hello', 'created_at' => self::T0]])),
            self::call('startEdit', 'a'),
            self::call('input', 'changed'),
            self::named('p', 'post', 'see https://x.test/1'),
            self::call('applyEdit'),
            self::resolve(0),
            self::await('p'),
        ], [self::deferred()]);
        self::assertSame(['ok' => false, 'reason' => 'busy'], $out['results'][4]);
        self::assertSame(['id' => 'a', 'draft' => 'changed'], $out['state']['editing']);
        self::assertSame('hello', $out['state']['entries'][1]['text']);
    }

    public function testApplyEditWithoutSessionIsNone(): void
    {
        $out = $this->scenario([
            self::call('load', self::feed([['id' => 'a', 'text' => 'hello', 'created_at' => self::T0]])),
            self::call('applyEdit'),
        ]);
        self::assertSame(['ok' => false, 'reason' => 'none'], $out['results'][1]);
        self::assertSame(['entries'], self::kinds($out));
    }

    public function testApplyEditOfAnEntryRemovedMeanwhileIsNone(): void
    {
        $out = $this->scenario([
            self::call('load', self::feed([['id' => 'a', 'text' => 'hello', 'created_at' => self::T0]])),
            self::call('startEdit', 'a'),
            self::call('remove', 'a'),
            self::call('applyEdit'),
        ]);
        self::assertSame(['ok' => false, 'reason' => 'none'], $out['results'][3]);
        self::assertSame(['entries', 'editing', 'entries', 'editing', 'document'], self::kinds($out));
    }

    public function testApplyEditWithEmptyDraftIsEmptyAndKeepsTheSession(): void
    {
        $out = $this->scenario([
            self::call('load', self::feed([['id' => 'a', 'text' => 'hello', 'created_at' => self::T0]])),
            self::call('startEdit', 'a'),
            self::call('input', " \n "),
            self::call('applyEdit'),
        ]);
        self::assertSame(['ok' => false, 'reason' => 'empty'], $out['results'][3]);
        self::assertSame(['id' => 'a', 'draft' => " \n "], $out['state']['editing']);
        self::assertSame(['entries', 'editing'], self::kinds($out));
    }

    public function testApplyEditUnchangedTextOnlyStopsTheEdit(): void
    {
        $out = $this->scenario([
            self::call('load', self::feed([['id' => 'a', 'text' => 'hello', 'created_at' => self::T0]])),
            self::call('startEdit', 'a'),
            self::call('input', '  hello  '),
            self::call('applyEdit'),
        ]);
        self::assertSame(['ok' => false, 'reason' => 'unchanged'], $out['results'][3]);
        self::assertNull($out['state']['editing']);
        self::assertArrayNotHasKey('updated_at', $out['state']['entries'][0]);
        self::assertSame(['entries', 'editing', 'editing'], self::kinds($out));
    }

    public function testApplyEditReusesThePreviewForTheSameLink(): void
    {
        $out = $this->scenario([
            self::call('load', self::feed([[
                'id' => 'a',
                'text' => 'see ' . self::URL_A,
                'created_at' => self::T0,
                'preview' => ['url' => self::URL_A, 'title' => 'Kept'],
            ]])),
            self::advance(60000),
            self::call('startEdit', 'a'),
            self::call('input', 'edited see ' . self::URL_A),
            self::call('applyEdit'),
        ]);
        self::assertSame(['ok' => true], $out['results'][4]);
        self::assertSame([], $out['state']['requests']);
        self::assertEquals([
            'id' => 'a',
            'text' => 'edited see ' . self::URL_A,
            'created_at' => self::T0,
            'updated_at' => self::iso(60),
            'preview' => ['url' => self::URL_A, 'title' => 'Kept'],
        ], $out['state']['entries'][0]);
        self::assertNull($out['state']['editing']);
        self::assertSame(['entries', 'editing', 'entries', 'editing', 'document'], self::kinds($out));
    }

    public function testApplyEditFetchesThePreviewForANewLink(): void
    {
        $out = $this->scenario([
            self::call('load', self::feed([['id' => 'a', 'text' => 'plain', 'created_at' => self::T0]])),
            self::call('startEdit', 'a'),
            self::call('input', 'now https://b.test/y'),
            self::call('applyEdit'),
        ]);
        self::assertSame(['ok' => true], $out['results'][3]);
        self::assertSame(['https://b.test/y'], $out['state']['requests']);
        self::assertSame(['url' => 'https://b.test/y', 'title' => 'Preview of https://b.test/y'], $out['state']['entries'][0]['preview']);
        self::assertSame(['entries', 'editing', 'busy', 'busy', 'entries', 'editing', 'document'], self::kinds($out));
    }

    public function testApplyEditShowsUpdatingWhileFetching(): void
    {
        $out = $this->scenario([
            self::call('load', self::feed([['id' => 'a', 'text' => 'plain', 'created_at' => self::T0]])),
            self::call('startEdit', 'a'),
            self::call('input', 'now https://b.test/y'),
            self::named('u', 'applyEdit'),
            self::call('busy'),
            self::resolve(0),
            self::await('u'),
            self::call('busy'),
        ], [self::deferred()]);
        self::assertSame('updating', $out['results'][4]);
        self::assertSame(['ok' => true], $out['results'][6]);
        self::assertNull($out['results'][7]);
        self::assertSame('https://b.test/y', $out['state']['entries'][0]['preview']['url']);
    }

    public function testApplyEditDropsThePreviewForAYoutubeLink(): void
    {
        $out = $this->scenario([
            self::call('load', self::feed([[
                'id' => 'a',
                'text' => 'see ' . self::URL_A,
                'created_at' => self::T0,
                'preview' => ['url' => self::URL_A, 'title' => 'Old'],
            ]])),
            self::call('startEdit', 'a'),
            self::call('input', 'watch https://youtu.be/dQw4w9WgXcQ'),
            self::call('applyEdit'),
        ]);
        self::assertSame(['ok' => true], $out['results'][3]);
        self::assertSame([], $out['state']['requests']);
        self::assertArrayNotHasKey('preview', $out['state']['entries'][0]);
        self::assertSame(['entries', 'editing', 'entries', 'editing', 'document'], self::kinds($out));
    }

    public function testApplyEditDeletesThePreviewWhenTheTextHasNoLink(): void
    {
        $out = $this->scenario([
            self::call('load', self::feed([[
                'id' => 'a',
                'text' => 'see ' . self::URL_A,
                'created_at' => self::T0,
                'preview' => ['url' => self::URL_A, 'title' => 'Old'],
            ]])),
            self::call('startEdit', 'a'),
            self::call('input', 'no link anymore'),
            self::call('applyEdit'),
        ]);
        self::assertSame(['ok' => true], $out['results'][3]);
        self::assertSame([], $out['state']['requests']);
        self::assertArrayNotHasKey('preview', $out['state']['entries'][0]);
        self::assertSame('no link anymore', $out['state']['entries'][0]['text']);
    }

    public function testApplyEditSavesWithoutPreviewWhenTheFetchFails(): void
    {
        $out = $this->scenario([
            self::call('load', self::feed([[
                'id' => 'a',
                'text' => 'see ' . self::URL_A,
                'created_at' => self::T0,
                'preview' => ['url' => self::URL_A, 'title' => 'Old'],
            ]])),
            self::call('startEdit', 'a'),
            self::call('input', 'now https://c.test/z'),
            self::call('applyEdit'),
        ], [self::answer(null)]);
        self::assertSame(['ok' => true], $out['results'][3]);
        self::assertSame(['https://c.test/z'], $out['state']['requests']);
        self::assertSame('now https://c.test/z', $out['state']['entries'][0]['text']);
        self::assertArrayNotHasKey('preview', $out['state']['entries'][0]);
        self::assertSame(['entries', 'editing', 'busy', 'busy', 'entries', 'editing', 'document'], self::kinds($out));
    }

    public function testApplyEditSetsUpdatedAtFromTheClockAndTruncatesTo2000(): void
    {
        $out = $this->scenario([
            self::call('load', self::feed([['id' => 'a', 'text' => 'hello', 'created_at' => self::T0]])),
            self::advance(3000),
            self::call('startEdit', 'a'),
            self::call('input', '  ' . str_repeat('b', 2100) . '  '),
            self::call('applyEdit'),
        ]);
        self::assertSame(str_repeat('b', 2000), $out['state']['entries'][0]['text']);
        self::assertSame(self::iso(3), $out['state']['entries'][0]['updated_at']);
        self::assertSame(self::T0, $out['state']['entries'][0]['created_at']);
    }

    public function testApplyEditAfterLoadDuringTheFetchIsStale(): void
    {
        $out = $this->scenario([
            self::call('load', self::feed([['id' => 'a', 'text' => 'hello', 'created_at' => self::T0]])),
            self::call('startEdit', 'a'),
            self::call('input', 'changed https://d.test/q'),
            self::named('u', 'applyEdit'),
            self::call('load', self::feed([['id' => 'a', 'text' => 'fresh', 'created_at' => self::T0]])),
            self::resolve(0),
            self::await('u'),
        ], [self::deferred()]);
        self::assertSame(['ok' => false, 'reason' => 'stale'], $out['results'][6]);
        self::assertSame([['id' => 'a', 'text' => 'fresh', 'created_at' => self::T0]], $out['state']['entries']);
        self::assertNull($out['state']['editing']);
        self::assertNull($out['state']['busy']);
        self::assertSame(['entries', 'editing', 'busy', 'entries', 'editing', 'busy'], self::kinds($out));
    }

    public function testApplyEditAfterAnotherSessionStartedIsStale(): void
    {
        $out = $this->scenario([
            self::call('load', self::feed([
                ['id' => 'a', 'text' => 'hello', 'created_at' => self::T0],
                ['id' => 'b', 'text' => 'world', 'created_at' => self::T0],
            ])),
            self::call('startEdit', 'a'),
            self::call('input', 'changed https://e.test/1'),
            self::named('u', 'applyEdit'),
            self::call('startEdit', 'b'),
            self::resolve(0),
            self::await('u'),
        ], [self::deferred()]);
        self::assertSame(['ok' => false, 'reason' => 'stale'], $out['results'][6]);
        self::assertSame('hello', $out['state']['entries'][0]['text']);
        self::assertArrayNotHasKey('updated_at', $out['state']['entries'][0]);
        self::assertSame(['id' => 'b', 'draft' => 'world'], $out['state']['editing']);
        self::assertNull($out['state']['busy']);
        self::assertSame(['entries', 'editing', 'busy', 'editing', 'busy'], self::kinds($out));
    }

    // remove

    public function testRemovingTheEditedEntryClearsTheSession(): void
    {
        $out = $this->scenario([
            self::call('load', self::feed([
                ['id' => 'a', 'text' => 'first', 'created_at' => self::T0],
                ['id' => 'b', 'text' => 'second', 'created_at' => self::T0],
            ])),
            self::call('startEdit', 'a'),
            self::call('remove', 'a'),
        ]);
        self::assertSame(['ok' => true], $out['results'][2]);
        self::assertNull($out['state']['editing']);
        self::assertSame(['b'], array_column($out['state']['entries'], 'id'));
        self::assertSame(['entries', 'editing', 'entries', 'editing', 'document'], self::kinds($out));
    }

    public function testRemovingAnotherEntryKeepsTheSession(): void
    {
        $out = $this->scenario([
            self::call('load', self::feed([
                ['id' => 'a', 'text' => 'first', 'created_at' => self::T0],
                ['id' => 'b', 'text' => 'second', 'created_at' => self::T0],
            ])),
            self::call('startEdit', 'a'),
            self::call('remove', 'b'),
        ]);
        self::assertSame(['id' => 'a', 'draft' => 'first'], $out['state']['editing']);
        self::assertSame(['entries', 'editing', 'entries', 'document'], self::kinds($out));
    }

    public function testRemovingAnUnknownIdDoesNothing(): void
    {
        $out = $this->scenario([
            self::call('load', self::feed([['id' => 'a', 'text' => 'x', 'created_at' => self::T0]])),
            self::call('remove', 'zzz'),
        ]);
        self::assertSame(['ok' => false, 'reason' => 'none'], $out['results'][1]);
        self::assertCount(1, $out['state']['entries']);
        self::assertSame(['entries'], self::kinds($out));
    }

    public function testRemovingWhileReadOnlyIsRefused(): void
    {
        $out = $this->scenario([
            self::call('load', self::feed([['id' => 'a', 'text' => 'x', 'created_at' => self::T0]])),
            self::call('setReadOnly', true),
            self::call('remove', 'a'),
        ]);
        self::assertSame(['ok' => false, 'reason' => 'readonly'], $out['results'][2]);
        self::assertCount(1, $out['state']['entries']);
        self::assertSame(['entries'], self::kinds($out));
    }

    public function testRemoveDuringTheFetchMakesApplyEditStale(): void
    {
        $out = $this->scenario([
            self::call('load', self::feed([['id' => 'a', 'text' => 'hello', 'created_at' => self::T0]])),
            self::call('startEdit', 'a'),
            self::call('input', 'changed https://f.test/1'),
            self::named('u', 'applyEdit'),
            self::call('remove', 'a'),
            self::resolve(0),
            self::await('u'),
        ], [self::deferred()]);
        self::assertSame(['ok' => false, 'reason' => 'stale'], $out['results'][6]);
        self::assertSame([], $out['state']['entries']);
        self::assertNull($out['state']['editing']);
        self::assertNull($out['state']['busy']);
    }

    // setReadOnly

    public function testSetReadOnlyStoresTheFlagAndEmitsNothing(): void
    {
        $out = $this->scenario([
            self::call('setReadOnly', true),
            self::call('readOnly'),
            self::call('setReadOnly', false),
            self::call('readOnly'),
        ]);
        self::assertTrue($out['results'][1]);
        self::assertFalse($out['results'][3]);
        self::assertSame([], $out['changes']);
    }

    // document

    public function testDocumentIsEmittedOnlyWhereTheViewStores(): void
    {
        $out = $this->scenario([
            self::call('load', self::feed([['id' => 'a', 'text' => 'x', 'created_at' => self::T0]])),
            self::call('startEdit', 'a'),
            self::call('input', 'y'),
            self::call('stopEdit'),
            self::call('post', 'plain'),
            self::call('startEdit', 'a'),
            self::call('input', 'x'),
            self::call('applyEdit'),
        ]);
        self::assertSame(
            ['entries', 'editing', 'editing', 'entries', 'document', 'editing', 'editing'],
            self::kinds($out),
        );
    }
}
