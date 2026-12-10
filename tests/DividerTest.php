<?php

declare(strict_types=1);

namespace Notebook\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Contract of the pure module public/static/notes/js/divider.js: wireDivider(element, config, { root }). No imports.
 * Run with node (skipped when node is missing); the element and root are node's EventTarget, with a fixed
 * getBoundingClientRect() on the element (left 100, top 40 unless a scenario says otherwise).
 *
 * config = { axis: 'x' | 'y', keys: [shrinkKey, growKey], step, size: { read(), write(value), store() },
 *            fromPointer(pointer, grab), reset?, grabFrom? }. The driver's fromPointer is pointer - grab and logs
 *            its arguments (op 'fromPointer').
 * - grabFrom() (optional): the coordinate the grab offset is measured from, read once at mouse down (op 'grabFrom').
 *   Without it the offset is measured from the element's own start edge (left for x, top for y).
 * - mousedown on the element: prevented; grab = pointer minus grabFrom() if given, else minus the element's left (x) or
 *   top (y).
 * - mousemove on root: size.write(fromPointer(pointer, grab)); no store.
 * - mouseup on root: both root listeners removed, size.store() once.
 * - keydown on the element with a key in keys: prevented; size.write(size.read() + direction * step), then store().
 *   The grow key is keys[1] (+1), the shrink key keys[0] (-1). Other keys: nothing, not prevented.
 * - dblclick on the element: reset() then store(), only when config.reset exists (no dblclick listener otherwise).
 *
 * Scenario (stdin JSON): { axis, keys, step, initial, resetValue, reset (bool: config.reset given), grabFromValue
 * (number: config.grabFrom is given and returns it; null: no grabFrom), rect: { left, top }, second (bool: a second
 * divider 'elementB' on the same root), events: [{ on: 'element' | 'elementB' | 'root', type, clientX?, clientY?,
 * key? }] }. The helper methods send the same number as clientX and clientY. Type 'setGrabFrom' (with value) changes
 * what grabFrom returns and is not dispatched.
 * Output: { log, states } where log holds {op: 'write' | 'store' | 'reset', on, value?},
 * {op: 'grabFrom', on}, {op: 'fromPointer', on, pointer, grab}, {op: 'event', on, type, prevented} (after dispatch)
 * and {op: 'preventDefault', on, type} (the spy).
 */
final class DividerTest extends TestCase
{
    private const MODULE = __DIR__ . '/../public/static/notes/js/divider.js';

    private const DRIVER = <<<'JS'
    import { wireDivider } from '__MODULE__';
    let input = '';
    process.stdin.setEncoding('utf8');
    process.stdin.on('data', (d) => { input += d; });
    process.stdin.on('end', () => {
      const s = JSON.parse(input);
      const log = [];
      const root = new EventTarget();
      let grabValue = s.grabFromValue;
      const mount = (name) => {
        const element = new EventTarget();
        element.getBoundingClientRect = () => ({ left: s.rect.left, top: s.rect.top, right: 0, bottom: 0, width: 0, height: 0 });
        let value = s.initial;
        const size = {
          read: () => value,
          write: (next) => { log.push({ op: 'write', on: name, value: next }); value = next; },
          store: () => { log.push({ op: 'store', on: name, value }); },
        };
        const config = {
          axis: s.axis, keys: s.keys, step: s.step, size,
          fromPointer: (pointer, grab) => { log.push({ op: 'fromPointer', on: name, pointer, grab }); return pointer - grab; },
        };
        if (s.grabFromValue !== null) {
          config.grabFrom = () => { log.push({ op: 'grabFrom', on: name }); return grabValue; };
        }
        if (s.reset) {
          config.reset = () => { log.push({ op: 'reset', on: name }); value = s.resetValue; };
        }
        wireDivider(element, config, { root });
        return { element, state: () => value };
      };
      const dividers = { element: mount('element') };
      if (s.second) dividers.elementB = mount('elementB');
      for (const ev of s.events) {
        if (ev.type === 'setGrabFrom') { grabValue = ev.value; continue; }
        const target = ev.on === 'root' ? root : dividers[ev.on].element;
        const event = Object.assign(new Event(ev.type, { cancelable: true }), {
          clientX: ev.clientX, clientY: ev.clientY, key: ev.key,
        });
        const entry = { op: 'event', on: ev.on, type: ev.type, prevented: false };
        log.push(entry);
        const prevent = event.preventDefault;
        event.preventDefault = () => {
          log.push({ op: 'preventDefault', on: ev.on, type: ev.type });
          prevent.call(event);
        };
        target.dispatchEvent(event);
        entry.prevented = event.defaultPrevented;
      }
      const states = Object.fromEntries(Object.entries(dividers).map(([name, d]) => [name, d.state()]));
      process.stdout.write(JSON.stringify({ log, states }));
    });
    JS;

    private static ?bool $nodeAvailable = null;

    protected function setUp(): void
    {
        if (!self::nodeAvailable()) {
            self::markTestSkipped('node is not installed');
        }
    }

    // Mouse drag

    public function testMouseDownTakesTheGrabOffsetOnTheXAxis(): void
    {
        // grab = 130 - left 100 = 30; move to 200 writes 200 - 30
        $out = $this->drive($this->scenario([
            $this->down(130),
            $this->move(200),
            $this->up(200),
        ]));
        self::assertSame(['write:170', 'store:170'], self::ops($out['log']));
    }

    public function testMouseDownTakesTheGrabOffsetOnTheYAxis(): void
    {
        // grab = 55 - top 40 = 15 (the left edge, 100, must not be used); move to 90 writes 75
        $out = $this->drive($this->scenario([
            $this->down(55),
            $this->move(90),
            $this->up(90),
        ], ['axis' => 'y', 'keys' => ['ArrowDown', 'ArrowUp']]));
        self::assertSame(['write:75', 'store:75'], self::ops($out['log']));
    }

    public function testMouseDownIsPreventedAndStoresNothing(): void
    {
        $out = $this->drive($this->scenario([$this->down(130)]));
        self::assertSame([], self::ops($out['log']));
        self::assertTrue($this->events($out['log'])[0]['prevented']);
        self::assertSame(1, self::countOps($out['log'], 'preventDefault'));
    }

    public function testEveryMoveWritesAndNoMoveStores(): void
    {
        $out = $this->drive($this->scenario([
            $this->down(130),
            $this->move(150),
            $this->move(180),
            $this->move(120),
        ]));
        self::assertSame(['write:120', 'write:150', 'write:90'], self::ops($out['log']));
    }

    public function testMouseUpStoresOnceAndDetachesTheMoveListener(): void
    {
        $out = $this->drive($this->scenario([
            $this->down(130),
            $this->move(200),
            $this->up(200),
            $this->move(250),
            $this->up(260),
        ]));
        self::assertSame(['write:170', 'store:170'], self::ops($out['log']), 'later moves and mouse ups do nothing');
        self::assertSame(170, $out['states']['element']);
    }

    public function testTwoConsecutiveDragsGrabAgain(): void
    {
        $out = $this->drive($this->scenario([
            $this->down(130),
            $this->move(200),
            $this->up(200),
            $this->down(150),
            $this->move(160),
            $this->up(160),
        ]));
        // second grab = 150 - 100 = 50, so 160 writes 110
        self::assertSame(['write:170', 'store:170', 'write:110', 'store:110'], self::ops($out['log']));
    }

    // grabFrom

    /** @return array<string, array{0: string, 1: list<string>, 2: int, 3: int, 4: int, 5: int}> */
    public static function grabFromAxes(): array
    {
        return [
            // grabFrom 150 (the left edge is 100): grab -20, move 200 writes 220
            'x axis' => ['x', ['ArrowLeft', 'ArrowRight'], 150, 130, 200, -20],
            // grabFrom 70 (the top edge is 40): grab -15, move 90 writes 105
            'y axis' => ['y', ['ArrowDown', 'ArrowUp'], 70, 55, 90, -15],
        ];
    }

    /** @param list<string> $keys */
    #[DataProvider('grabFromAxes')]
    public function testGrabFromReplacesTheEdgeAsTheGrabOrigin(
        string $axis,
        array $keys,
        int $grabFrom,
        int $down,
        int $move,
        int $grab,
    ): void {
        $out = $this->drive($this->scenario([
            $this->down($down),
            $this->move($move),
            $this->up($move),
        ], ['axis' => $axis, 'keys' => $keys, 'grabFromValue' => $grabFrom]));
        self::assertSame([['op' => 'fromPointer', 'on' => 'element', 'pointer' => $move, 'grab' => $grab]], $this->calls($out['log'], 'fromPointer'));
        self::assertSame(['write:' . ($move - $grab), 'store:' . ($move - $grab)], self::ops($out['log']));
        self::assertSame(1, self::countOps($out['log'], 'grabFrom'));
    }

    public function testGrabFromIsReadOnceAtMouseDown(): void
    {
        // grab = 130 - 150 = -20 at mouse down; setting grabFrom to 300 mid-drag must not change it
        $out = $this->drive($this->scenario([
            $this->down(130),
            $this->setGrabFrom(300),
            $this->move(200),
            $this->move(250),
            $this->up(250),
        ], ['grabFromValue' => 150]));
        self::assertSame(1, self::countOps($out['log'], 'grabFrom'), 'grabFrom is read at mouse down only');
        self::assertSame(
            [-20, -20],
            array_column($this->calls($out['log'], 'fromPointer'), 'grab'),
            'later moves keep the grab taken at mouse down',
        );
        self::assertSame(['write:220', 'write:270', 'store:270'], self::ops($out['log']));
    }

    public function testWithoutGrabFromTheGrabIsMeasuredFromTheEdge(): void
    {
        // no grabFrom: grab = 130 - left 100 = 30 (the x edge), and grabFrom is never read
        $out = $this->drive($this->scenario([
            $this->down(130),
            $this->move(200),
            $this->up(200),
        ]));
        self::assertSame([30], array_column($this->calls($out['log'], 'fromPointer'), 'grab'));
        self::assertSame(0, self::countOps($out['log'], 'grabFrom'));
    }

    // Keys

    /** @return array<string, array{0: string, 1: list<string>, 2: string, 3: string}> axis, keys, grow, shrink */
    public static function axes(): array
    {
        return [
            'x axis: ArrowRight grows' => ['x', ['ArrowLeft', 'ArrowRight'], 'ArrowRight', 'ArrowLeft'],
            'y axis: ArrowUp grows' => ['y', ['ArrowDown', 'ArrowUp'], 'ArrowUp', 'ArrowDown'],
        ];
    }

    #[DataProvider('axes')]
    public function testKeysStepBothDirections(string $axis, array $keys, string $grow, string $shrink): void
    {
        // step 20 from 200
        $out = $this->drive($this->scenario([
            $this->key($grow),
            $this->key($shrink),
        ], ['axis' => $axis, 'keys' => $keys]));
        self::assertSame(['write:220', 'store:220', 'write:200', 'store:200'], self::ops($out['log']));
        self::assertSame([true, true], array_column($this->events($out['log']), 'prevented'));
    }

    public function testOtherKeysAreIgnoredAndNotPrevented(): void
    {
        $out = $this->drive($this->scenario([
            $this->key('ArrowUp'),
            $this->key('ArrowDown'),
            $this->key('Enter'),
        ]));
        self::assertSame([], self::ops($out['log']));
        self::assertSame([false, false, false], array_column($this->events($out['log']), 'prevented'));
        self::assertSame(0, self::countOps($out['log'], 'preventDefault'));
    }

    // Double click

    public function testDoubleClickResetsAndStoresWhenResetIsGiven(): void
    {
        $out = $this->drive($this->scenario([
            ['on' => 'element', 'type' => 'dblclick'],
        ], ['reset' => true, 'resetValue' => 300]));
        self::assertSame(['reset', 'store:300'], self::ops($out['log']));
        self::assertSame(300, $out['states']['element']);
    }

    public function testDoubleClickDoesNothingWithoutReset(): void
    {
        $out = $this->drive($this->scenario([
            ['on' => 'element', 'type' => 'dblclick'],
        ]));
        self::assertSame([], self::ops($out['log']));
        self::assertSame(200, $out['states']['element']);
    }

    // Two dividers

    public function testSecondDividerDoesNotInterfere(): void
    {
        $out = $this->drive($this->scenario([
            $this->down(130),
            $this->move(200),
            $this->up(200),
            ['on' => 'elementB', 'type' => 'mousedown', 'clientX' => 130, 'clientY' => 130],
            $this->move(160),
            $this->up(160),
        ], ['second' => true]));
        self::assertSame(['write:170', 'store:170'], self::ops($out['log'], 'element'));
        self::assertSame(['write:130', 'store:130'], self::ops($out['log'], 'elementB'));
        self::assertSame(170, $out['states']['element']);
        self::assertSame(130, $out['states']['elementB']);
    }

    // Harness

    /** @param list<array<string, mixed>> $events */
    private function scenario(array $events, array $overrides = []): array
    {
        return array_merge([
            'axis' => 'x',
            'keys' => ['ArrowLeft', 'ArrowRight'],
            'step' => 20,
            'initial' => 200,
            'resetValue' => 300,
            'reset' => false,
            'grabFromValue' => null,
            'rect' => ['left' => 100, 'top' => 40],
            'second' => false,
            'events' => $events,
        ], $overrides);
    }

    private function down(int $clientX): array
    {
        return ['on' => 'element', 'type' => 'mousedown', 'clientX' => $clientX, 'clientY' => $clientX];
    }

    private function move(int $clientX): array
    {
        return ['on' => 'root', 'type' => 'mousemove', 'clientX' => $clientX, 'clientY' => $clientX];
    }

    private function up(int $clientX): array
    {
        return ['on' => 'root', 'type' => 'mouseup', 'clientX' => $clientX, 'clientY' => $clientX];
    }

    private function setGrabFrom(int $value): array
    {
        return ['on' => 'root', 'type' => 'setGrabFrom', 'value' => $value];
    }

    private function key(string $key): array
    {
        return ['on' => 'element', 'type' => 'keydown', 'key' => $key];
    }

    /**
     * Writes and stores as "write:<value>", "store:<value>" or "reset" for one divider (default 'element').
     *
     * @param list<array<string, mixed>> $log
     * @return list<string>
     */
    private static function ops(array $log, string $on = 'element'): array
    {
        $out = [];
        foreach ($log as $entry) {
            if (($entry['on'] ?? null) !== $on) {
                continue;
            }
            $out[] = match ($entry['op']) {
                'write' => 'write:' . $entry['value'],
                'store' => 'store:' . $entry['value'],
                'reset' => 'reset',
                default => null,
            };
        }
        return array_values(array_filter($out, static fn (?string $op): bool => $op !== null));
    }

    /**
     * @param list<array<string, mixed>> $log
     * @return list<array<string, mixed>>
     */
    private static function calls(array $log, string $op): array
    {
        return array_values(array_filter($log, static fn (array $entry): bool => $entry['op'] === $op));
    }

    /** @param list<array<string, mixed>> $log */
    private static function countOps(array $log, string $op): int
    {
        return count(array_filter($log, static fn (array $entry): bool => $entry['op'] === $op));
    }

    /**
     * @param list<array<string, mixed>> $log
     * @return list<array<string, mixed>>
     */
    private function events(array $log): array
    {
        return array_values(array_filter($log, static fn (array $entry): bool => $entry['op'] === 'event'));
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
        $out = json_decode((string) $stdout, true, 512, JSON_THROW_ON_ERROR);
        return $out;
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
