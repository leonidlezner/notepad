<?php

declare(strict_types=1);

namespace Notebook\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Contract of the event emitter public/static/notes/js/events.js. Listeners are JavaScript
 * functions, so each test runs its own small script against the module in a fresh node process
 * (skipped when node is missing). The script's return value is printed as JSON.
 */
final class EventsTest extends TestCase
{
    use RunsNode;

    /** Runs the body inside an async function that has the module as `m`; returns its JSON result. */
    private function js(string $body): mixed
    {
        return $this->node('events.mjs', ['body' => $body]);
    }

    public function testListenersRunInRegistrationOrderWithArguments(): void
    {
        $result = $this->js(<<<'JS'
            const calls = [];
            m.on('save', (a, b) => calls.push(['first', a, b]));
            m.on('save', (a, b) => calls.push(['second', a, b]));
            m.emit('save', 1, 'x');
            return calls;
            JS);
        self::assertSame([['first', 1, 'x'], ['second', 1, 'x']], $result);
    }

    public function testEmitReturnsUndefined(): void
    {
        $result = $this->js(<<<'JS'
            m.on('ping', () => 42);
            return m.emit('ping') === undefined;
            JS);
        self::assertTrue($result);
    }

    public function testEmitWithoutListenersDoesNothing(): void
    {
        $result = $this->js(<<<'JS'
            return m.emit('nobody-listens', 1, 2) === undefined;
            JS);
        self::assertTrue($result);
    }

    public function testEmitIsSynchronous(): void
    {
        $result = $this->js(<<<'JS'
            const trace = [];
            m.on('tick', () => trace.push('listener'));
            m.emit('tick');
            trace.push('after emit');
            return trace;
            JS);
        self::assertSame(['listener', 'after emit'], $result);
    }

    public function testUnsubscribeRemovesOnlyThatRegistration(): void
    {
        $result = $this->js(<<<'JS'
            const calls = [];
            const listener = () => calls.push('same');
            const unsubscribeFirst = m.on('tick', listener);
            m.on('tick', listener);
            unsubscribeFirst();
            m.emit('tick');
            return calls;
            JS);
        self::assertSame(['same'], $result, 'the second registration of the same listener stays');
    }

    public function testUnsubscribeTwiceIsHarmless(): void
    {
        $result = $this->js(<<<'JS'
            const calls = [];
            const unsubscribeFirst = m.on('tick', () => calls.push('first'));
            m.on('tick', () => calls.push('second'));
            unsubscribeFirst();
            unsubscribeFirst();
            m.emit('tick');
            return calls;
            JS);
        self::assertSame(['second'], $result);
    }

    public function testEventNamesAreIndependent(): void
    {
        $result = $this->js(<<<'JS'
            const calls = [];
            const unsubscribe = m.on('a', () => calls.push('a'));
            m.on('b', () => calls.push('b'));
            m.emit('b');
            unsubscribe();
            m.emit('a');
            m.emit('b');
            return calls;
            JS);
        self::assertSame(['b', 'b'], $result);
    }

    public function testSameListenerRegisteredTwiceIsCalledTwice(): void
    {
        $result = $this->js(<<<'JS'
            let count = 0;
            const listener = () => { count++; };
            m.on('tick', listener);
            m.on('tick', listener);
            m.emit('tick');
            return count;
            JS);
        self::assertSame(2, $result);
    }

    public function testErrorDoesNotStopOtherListenersAndFirstErrorIsRethrown(): void
    {
        $result = $this->js(<<<'JS'
            const calls = [];
            m.on('boom', () => { calls.push('one'); throw new Error('first'); });
            m.on('boom', () => { calls.push('two'); throw new Error('second'); });
            m.on('boom', () => { calls.push('three'); });
            let message = null;
            try {
              m.emit('boom');
            } catch (e) {
              message = e.message;
            }
            return { calls, message };
            JS);
        self::assertSame(['one', 'two', 'three'], $result['calls']);
        self::assertSame('first', $result['message']);
    }

    public function testEmitRunsSnapshotOfListeners(): void
    {
        $result = $this->js(<<<'JS'
            const trace = [];
            const unsubscribeSelf = m.on('tick', () => {
              trace.push('l1');
              unsubscribeSelf();
              m.on('tick', () => trace.push('added'));
            });
            m.on('tick', () => trace.push('l2'));
            m.emit('tick');
            const firstRun = [...trace];
            trace.length = 0;
            m.emit('tick');
            return { firstRun, secondRun: trace };
            JS);
        self::assertSame(['l1', 'l2'], $result['firstRun'], 'listeners added during emit wait for the next emit');
        self::assertSame(['l2', 'added'], $result['secondRun'], 'a self-unsubscribed listener is gone');
    }

    public function testEmitAsyncStartsAllListenersBeforeAwaiting(): void
    {
        $result = $this->js(<<<'JS'
            const trace = [];
            let releaseFirst;
            m.on('load', () => {
              trace.push('start1');
              return new Promise((resolve) => { releaseFirst = resolve; });
            });
            m.on('load', () => { trace.push('start2'); return Promise.resolve(); });
            const done = m.emitAsync('load');
            trace.push('after call');
            releaseFirst();
            await done;
            return trace;
            JS);
        self::assertSame(['start1', 'start2', 'after call'], $result);
    }

    public function testEmitAsyncAwaitsAsyncListeners(): void
    {
        $result = $this->js(<<<'JS'
            let finished = false;
            m.on('load', async () => {
              await new Promise((resolve) => setTimeout(resolve, 20));
              finished = true;
            });
            const value = await m.emitAsync('load');
            return { value: value === undefined ? 'undefined' : value, finished };
            JS);
        self::assertSame('undefined', $result['value'], 'resolves with undefined');
        self::assertTrue($result['finished'], 'resolves only after the listener finished');
    }

    public function testEmitAsyncWithoutListenersResolves(): void
    {
        $result = $this->js(<<<'JS'
            const value = await m.emitAsync('nobody-listens', 1);
            return value === undefined;
            JS);
        self::assertTrue($result);
    }

    public function testEmitAsyncRejectsWithRejection(): void
    {
        $result = $this->js(<<<'JS'
            m.on('load', () => Promise.reject(new Error('network down')));
            m.on('load', () => Promise.resolve());
            try {
              await m.emitAsync('load');
              return 'resolved';
            } catch (e) {
              return e.message;
            }
            JS);
        self::assertSame('network down', $result);
    }

    public function testEmitAsyncSyncThrowBecomesRejection(): void
    {
        $result = $this->js(<<<'JS'
            m.on('load', () => { throw new Error('sync boom'); });
            let threwSynchronously = false;
            let promise;
            try {
              promise = m.emitAsync('load');
            } catch (e) {
              threwSynchronously = true;
            }
            let message = null;
            try {
              await promise;
            } catch (e) {
              message = e.message;
            }
            return { threwSynchronously, message };
            JS);
        self::assertFalse($result['threwSynchronously'], 'emitAsync must not throw synchronously');
        self::assertSame('sync boom', $result['message']);
    }

    public function testEmitAsyncPassesArguments(): void
    {
        $result = $this->js(<<<'JS'
            const seen = [];
            m.on('save', (a, b) => { seen.push([a, b]); });
            await m.emitAsync('save', 'note', 7);
            return seen;
            JS);
        self::assertSame([['note', 7]], $result);
    }
}
