<?php

declare(strict_types=1);

namespace Notebook\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Contract of the pure module public/static/notes/js/preference.js (no imports). Run with node (skipped when node
 * is missing).
 *
 * API (the storage is a port: getItem(key) -> string|null, setItem(key, value)):
 * - createPreference({ storage, key, fallback, parse, serialize }) -> { get(), set(value) }
 *   get(): the first call reads storage once (getItem), parses the stored string and caches the result. A missing,
 *   unparsable or invalid value gives the fallback. A throwing getItem gives the fallback. The result is cached
 *   either way: getItem is never retried.
 *   set(value): caches the value, then setItem(key, serialize(value)). A throwing setItem is swallowed. set does
 *   not read storage.
 * - numberFormat({ fallback }) -> { fallback, parse, serialize }: parse = parseFloat(stored) when finite, else the
 *   fallback; serialize = String(value).
 * - enumFormat({ values, fallback }): parse = stored when it is one of values, else the fallback; serialize = String.
 * - flagFormat({ on, off, fallbackIsOn }): fallback = fallbackIsOn; parse = true for the stored word on, false for
 *   off, else the fallback; serialize = on | off.
 * - jsonFormat({ fallback, normalize }): parse = JSON.parse; invalid JSON or a non-object (null, number, string,
 *   boolean) gives the fallback; otherwise normalize(parsed). serialize = JSON.stringify.
 *
 * Scenario (stdin JSON): { format: { helper, options, normalize? }, key, storage (initial contents), throwOnGet,
 * throwOnSet, steps: [{ call: 'get' | 'set', args }] }. format.normalize names a validator in the driver:
 * 'bin' is the bin layout rule (height finite and >= 60 else null, collapsed only when === true).
 * Output: { results (get: value; set: null; a throw: {threw}), storage (final contents), log (every storage call:
 * {op: 'getItem', key} or {op: 'setItem', key, value}) }.
 */
final class PreferenceTest extends TestCase
{
    private const MODULE = __DIR__ . '/../public/static/notes/js/preference.js';

    private const DRIVER = <<<'JS'
    import * as mod from '__MODULE__';
    let input = '';
    process.stdin.setEncoding('utf8');
    process.stdin.on('data', (d) => { input += d; });
    process.stdin.on('end', () => {
      const s = JSON.parse(input);
      const plain = (value) => (value === undefined ? null : JSON.parse(JSON.stringify(value)));
      const normalizers = {
        bin: (stored) => ({
          collapsed: stored.collapsed === true,
          height: Number.isFinite(stored.height) && stored.height >= 60 ? stored.height : null,
        }),
      };
      const log = [];
      const data = { ...(s.storage || {}) };
      const storage = {
        getItem(key) {
          log.push({ op: 'getItem', key });
          if (s.throwOnGet) throw new Error('storage blocked');
          return Object.prototype.hasOwnProperty.call(data, key) ? data[key] : null;
        },
        setItem(key, value) {
          log.push({ op: 'setItem', key, value: String(value) });
          if (s.throwOnSet) throw new Error('quota exceeded');
          data[key] = String(value);
        },
      };
      const f = s.format;
      const options = f.normalize ? { ...f.options, normalize: normalizers[f.normalize] } : f.options;
      const pref = mod.createPreference({ storage, key: s.key, ...mod[f.helper](options) });
      const results = s.steps.map((step) => {
        try {
          return plain(pref[step.call](...(step.args || [])));
        } catch (e) {
          return { threw: e.message };
        }
      });
      process.stdout.write(JSON.stringify({ results, storage: data, log }));
    });
    JS;

    private static ?bool $nodeAvailable = null;

    /**
     * One entry per format: the format helper call, the key, a valid stored string and the value it reads as, an
     * invalid stored string (reads as the fallback), the fallback, a value to set and its exact stored string.
     *
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function formats(): array
    {
        $base = 'notebook:alice:';
        return [
            'number (sidebar width)' => [[
                'format' => ['helper' => 'numberFormat', 'options' => ['fallback' => 280]],
                'key' => $base . 'sidebar-width',
                'valid' => '320', 'validValue' => 320,
                'invalid' => 'wide', 'fallback' => 280,
                'other' => 340, 'otherStored' => '340',
            ]],
            'number (split)' => [[
                'format' => ['helper' => 'numberFormat', 'options' => ['fallback' => 0.5]],
                'key' => $base . 'split',
                'valid' => '0.25', 'validValue' => 0.25,
                'invalid' => 'half', 'fallback' => 0.5,
                'other' => 0.75, 'otherStored' => '0.75',
            ]],
            'enum (view mode)' => [[
                'format' => ['helper' => 'enumFormat', 'options' => ['values' => ['editor', 'split', 'preview'], 'fallback' => 'split']],
                'key' => $base . 'view-mode',
                'valid' => 'preview', 'validValue' => 'preview',
                'invalid' => 'wide', 'fallback' => 'split',
                'other' => 'editor', 'otherStored' => 'editor',
            ]],
            'enum (view mode compact)' => [[
                'format' => ['helper' => 'enumFormat', 'options' => ['values' => ['editor', 'preview'], 'fallback' => 'editor']],
                'key' => $base . 'view-mode-compact',
                'valid' => 'preview', 'validValue' => 'preview',
                'invalid' => 'split', 'fallback' => 'editor',
                'other' => 'editor', 'otherStored' => 'editor',
            ]],
            'flag (sidebar)' => [[
                'format' => ['helper' => 'flagFormat', 'options' => ['on' => 'collapsed', 'off' => 'open', 'fallbackIsOn' => false]],
                'key' => $base . 'sidebar',
                'valid' => 'collapsed', 'validValue' => true,
                'invalid' => 'folded', 'fallback' => false,
                'other' => true, 'otherStored' => 'collapsed',
            ]],
            'flag (scroll sync)' => [[
                'format' => ['helper' => 'flagFormat', 'options' => ['on' => '1', 'off' => '0', 'fallbackIsOn' => true]],
                'key' => $base . 'scroll-sync',
                'valid' => '0', 'validValue' => false,
                'invalid' => 'yes', 'fallback' => true,
                'other' => false, 'otherStored' => '0',
            ]],
            'json (bin layout)' => [[
                'format' => ['helper' => 'jsonFormat', 'options' => ['fallback' => ['collapsed' => false, 'height' => null]], 'normalize' => 'bin'],
                'key' => $base . 'bin',
                'valid' => '{"collapsed":true,"height":120}', 'validValue' => ['collapsed' => true, 'height' => 120],
                'invalid' => '{oops', 'fallback' => ['collapsed' => false, 'height' => null],
                'other' => ['collapsed' => true, 'height' => 200], 'otherStored' => '{"collapsed":true,"height":200}',
            ]],
        ];
    }

    /** @return array<string, array{0: string, 1: mixed}> */
    public static function binLayouts(): array
    {
        $fallback = ['collapsed' => false, 'height' => null];
        return [
            'valid' => ['{"collapsed":true,"height":120}', ['collapsed' => true, 'height' => 120]],
            'height below 60 is null' => ['{"collapsed":true,"height":59}', ['collapsed' => true, 'height' => null]],
            'height 60 is kept' => ['{"collapsed":false,"height":60}', ['collapsed' => false, 'height' => 60]],
            'height as string is null' => ['{"collapsed":false,"height":"120"}', ['collapsed' => false, 'height' => null]],
            'collapsed must be true' => ['{"collapsed":"true","height":120}', ['collapsed' => false, 'height' => 120]],
            'collapsed 1 is not true' => ['{"collapsed":1,"height":null}', ['collapsed' => false, 'height' => null]],
            'missing keys' => ['{"height":300}', ['collapsed' => false, 'height' => 300]],
            'JSON null is a non-object' => ['null', $fallback],
            'JSON number is a non-object' => ['42', $fallback],
            'JSON string is a non-object' => ['"text"', $fallback],
            'JSON boolean is a non-object' => ['true', $fallback],
            'invalid JSON' => ['{oops', $fallback],
        ];
    }

    protected function setUp(): void
    {
        if (!self::nodeAvailable()) {
            self::markTestSkipped('node is not installed');
        }
    }

    // Shared rules, once per format

    #[DataProvider('formats')]
    public function testMissingStoredValueGivesFallback(array $f): void
    {
        $out = $this->runFormat($f, ['steps' => [self::get()]]);
        self::assertSame($f['fallback'], $out['results'][0]);
    }

    #[DataProvider('formats')]
    public function testInvalidStoredValueGivesFallback(array $f): void
    {
        $out = $this->runFormat($f, ['storage' => [$f['key'] => $f['invalid']], 'steps' => [self::get()]]);
        self::assertSame($f['fallback'], $out['results'][0]);
    }

    #[DataProvider('formats')]
    public function testValidStoredValueIsRead(array $f): void
    {
        $out = $this->runFormat($f, ['storage' => [$f['key'] => $f['valid']], 'steps' => [self::get()]]);
        self::assertSame($f['validValue'], $out['results'][0]);
    }

    #[DataProvider('formats')]
    public function testThrowingReadGivesFallbackAndIsNotRetried(array $f): void
    {
        $out = $this->runFormat($f, [
            'storage' => [$f['key'] => $f['valid']],
            'throwOnGet' => true,
            'steps' => [self::get(), self::get(), self::get()],
        ]);
        self::assertSame([$f['fallback'], $f['fallback'], $f['fallback']], $out['results']);
        self::assertSame(1, self::countOps($out['log'], 'getItem'), 'a blocked read is cached too');
    }

    #[DataProvider('formats')]
    public function testThrowingWriteIsSwallowedAndValueStaysVisible(array $f): void
    {
        $out = $this->runFormat($f, [
            'throwOnSet' => true,
            'steps' => [self::set($f['other']), self::get()],
        ]);
        self::assertSame(null, $out['results'][0], 'set does not throw');
        self::assertSame($f['other'], $out['results'][1]);
        self::assertSame(1, self::countOps($out['log'], 'setItem'));
        self::assertSame([], $out['storage']);
    }

    #[DataProvider('formats')]
    public function testStorageIsReadOnceAndCached(array $f): void
    {
        $steps = array_fill(0, 5, self::get());
        $out = $this->runFormat($f, ['storage' => [$f['key'] => $f['valid']], 'steps' => $steps]);
        self::assertSame(array_fill(0, 5, $f['validValue']), $out['results']);
        self::assertSame(1, self::countOps($out['log'], 'getItem'));
        self::assertSame($f['key'], $out['log'][0]['key']);
    }

    #[DataProvider('formats')]
    public function testSetIsVisibleToGetWithoutReadingStorage(array $f): void
    {
        $out = $this->runFormat($f, [
            'storage' => [$f['key'] => $f['valid']],
            'steps' => [self::set($f['other']), self::get(), self::get()],
        ]);
        self::assertSame([null, $f['other'], $f['other']], $out['results']);
        self::assertSame(0, self::countOps($out['log'], 'getItem'));
    }

    #[DataProvider('formats')]
    public function testSetWritesThroughTheExactString(array $f): void
    {
        $out = $this->runFormat($f, ['steps' => [self::set($f['other'])]]);
        self::assertSame(
            [['op' => 'setItem', 'key' => $f['key'], 'value' => $f['otherStored']]],
            $out['log'],
        );
        self::assertSame([$f['key'] => $f['otherStored']], $out['storage']);
    }

    #[DataProvider('formats')]
    public function testSetAfterReadWritesThroughAndUpdatesCache(array $f): void
    {
        $out = $this->runFormat($f, [
            'storage' => [$f['key'] => $f['valid']],
            'steps' => [self::get(), self::set($f['other']), self::get()],
        ]);
        self::assertSame([$f['validValue'], null, $f['other']], $out['results']);
        self::assertSame($f['otherStored'], $out['storage'][$f['key']]);
        self::assertSame(1, self::countOps($out['log'], 'getItem'));
    }

    // Number

    public function testNumberIsStoredAsPlainString(): void
    {
        $f = self::formats()['number (split)'][0];
        $out = $this->runFormat($f, ['steps' => [self::set(0.5), self::set(1)]]);
        self::assertSame(['0.5', '1'], array_column($out['log'], 'value'));
    }

    public function testNumberReadsLeadingNumberLikeParseFloat(): void
    {
        $f = self::formats()['number (sidebar width)'][0];
        $out = $this->runFormat($f, [
            'storage' => [$f['key'] => '280px'],
            'steps' => [self::get()],
        ]);
        self::assertSame(280, $out['results'][0]);
    }

    public function testNumberInfinityIsInvalid(): void
    {
        $f = self::formats()['number (sidebar width)'][0];
        $out = $this->runFormat($f, [
            'storage' => [$f['key'] => 'Infinity'],
            'steps' => [self::get()],
        ]);
        self::assertSame(280, $out['results'][0]);
    }

    // Flag

    public function testFlagOnlyTheExactOnWordIsOn(): void
    {
        $f = self::formats()['flag (sidebar)'][0];
        $out = $this->runFormat($f, [
            'storage' => [$f['key'] => 'Collapsed'],
            'steps' => [self::get()],
        ]);
        self::assertSame(false, $out['results'][0], 'the stored word is compared exactly');
    }

    public function testScrollSyncAnythingButZeroIsOn(): void
    {
        $f = self::formats()['flag (scroll sync)'][0];
        $out = $this->runFormat($f, [
            'storage' => [$f['key'] => '1'],
            'steps' => [self::get()],
        ]);
        self::assertSame(true, $out['results'][0]);
    }

    // Enum

    public function testCompactModeOnlyPreviewIsPreview(): void
    {
        $f = self::formats()['enum (view mode compact)'][0];
        $out = $this->runFormat($f, [
            'storage' => [$f['key'] => 'split'],
            'steps' => [self::get()],
        ]);
        self::assertSame('editor', $out['results'][0]);
    }

    // JSON

    /** @param mixed $expected */
    #[DataProvider('binLayouts')]
    public function testBinLayoutValidation(string $stored, mixed $expected): void
    {
        $f = self::formats()['json (bin layout)'][0];
        $out = $this->runFormat($f, [
            'storage' => [$f['key'] => $stored],
            'steps' => [self::get()],
        ]);
        self::assertSame($expected, $out['results'][0]);
    }

    public function testBinLayoutSerializesCollapsedFirst(): void
    {
        $f = self::formats()['json (bin layout)'][0];
        $out = $this->runFormat($f, [
            'steps' => [self::set(['collapsed' => false, 'height' => null])],
        ]);
        self::assertSame('{"collapsed":false,"height":null}', $out['log'][0]['value']);
    }

    // Harness

    /** @return array{call: string, args: list<mixed>} */
    private static function get(): array
    {
        return ['call' => 'get', 'args' => []];
    }

    private static function set(mixed $value): array
    {
        return ['call' => 'set', 'args' => [$value]];
    }

    /** @param list<array<string, mixed>> $log */
    private static function countOps(array $log, string $op): int
    {
        return count(array_filter($log, static fn (array $entry): bool => $entry['op'] === $op));
    }

    /**
     * @param array<string, mixed> $f one entry of formats()
     * @param array<string, mixed> $overrides storage, throwOnGet, throwOnSet and steps
     * @return array{results: list<mixed>, storage: array<string, string>, log: list<array<string, string>>}
     */
    private function runFormat(array $f, array $overrides): array
    {
        $scenario = [
            'format' => $f['format'],
            'key' => $f['key'],
            'storage' => [],
            'throwOnGet' => false,
            'throwOnSet' => false,
            'steps' => [],
        ];
        return $this->drive(array_merge($scenario, $overrides));
    }

    private function drive(array $scenario): array
    {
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
}
