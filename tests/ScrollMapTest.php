<?php

declare(strict_types=1);

namespace Notebook\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Contract of the pure scroll-sync module public/static/notes/js/scroll-map.js. The ES module is
 * run with node (skipped when node is missing); each call passes its arguments as JSON.
 *
 * Blocks: lines are 1-based with an exclusive end line; top and height are preview pixels.
 */
final class ScrollMapTest extends TestCase
{
    private const MODULE = __DIR__ . '/../public/static/notes/js/scroll-map.js';

    /** Gap lines 2 and 5-9 are blank lines between the blocks. */
    private const BLOCKS = [
        ['startLine' => 1, 'endLine' => 2, 'top' => 0, 'height' => 20],
        ['startLine' => 3, 'endLine' => 5, 'top' => 50, 'height' => 200],
        ['startLine' => 10, 'endLine' => 11, 'top' => 400, 'height' => 30],
    ];

    /** A 2-line block followed by a 40-line code block. */
    private const TALL_BLOCKS = [
        ['startLine' => 1, 'endLine' => 3, 'top' => 0, 'height' => 40],
        ['startLine' => 3, 'endLine' => 43, 'top' => 40, 'height' => 4000],
    ];

    private static ?bool $nodeAvailable = null;

    private function call(string $fn, array $args): mixed
    {
        if (!self::nodeAvailable()) {
            self::markTestSkipped('node is not installed');
        }
        $module = self::MODULE;
        $code = str_replace(
            '__MODULE__',
            'file://' . $module,
            <<<'JS'
            import * as m from '__MODULE__';
            let input = '';
            process.stdin.setEncoding('utf8');
            process.stdin.on('data', (d) => { input += d; });
            process.stdin.on('end', () => {
              const { fn, args } = JSON.parse(input);
              const result = m[fn](...args);
              process.stdout.write(JSON.stringify(result === undefined ? null : result));
            });
            JS,
        );
        $process = proc_open(
            ['node', '--input-type=module', '-e', $code],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        fwrite($pipes[0], json_encode(['fn' => $fn, 'args' => $args], JSON_THROW_ON_ERROR));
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

    private function top(float $line, array $blocks = self::BLOCKS): mixed
    {
        return $this->call('previewTopForLine', [$line, $blocks]);
    }

    private function line(float $y, array $blocks = self::BLOCKS): mixed
    {
        return $this->call('lineForPreviewTop', [$y, $blocks]);
    }

    private function assertNear(float $expected, mixed $actual, string $message = ''): void
    {
        self::assertIsNumeric($actual, $message);
        self::assertEqualsWithDelta($expected, (float) $actual, 1e-6, $message);
    }

    public function testPreviewTopBeforeFirstBlockIsZero(): void
    {
        $this->assertNear(0, $this->top(0.5));
        $this->assertNear(0, $this->top(1));
    }

    public function testPreviewTopInterpolatesInsideBlock(): void
    {
        $this->assertNear(10, $this->top(1.5));
        $this->assertNear(150, $this->top(4));
        $this->assertNear(200, $this->top(4.5));
        $this->assertNear(415, $this->top(10.5));
    }

    public function testPreviewTopOfExactBlockStartIsBlockTop(): void
    {
        $this->assertNear(50, $this->top(3));
        $this->assertNear(400, $this->top(10));
    }

    public function testPreviewTopInGapIsTopOfNextBlock(): void
    {
        $this->assertNear(50, $this->top(2));
        $this->assertNear(50, $this->top(2.7));
        $this->assertNear(400, $this->top(5));
        $this->assertNear(400, $this->top(7.2));
        $this->assertNear(400, $this->top(9.9));
    }

    public function testPreviewTopAfterLastBlockIsLastBottom(): void
    {
        $this->assertNear(430, $this->top(11));
        $this->assertNear(430, $this->top(25));
    }

    public function testPreviewTopInTallBlockVersusFewLines(): void
    {
        $this->assertNear(20, $this->top(2, self::TALL_BLOCKS));
        $this->assertNear(2040, $this->top(23, self::TALL_BLOCKS));
        $this->assertNear(40, $this->top(3, self::TALL_BLOCKS));
    }

    public function testPreviewTopEmptyBlocksIsNull(): void
    {
        $this->assertNull($this->top(3, []));
    }

    public function testLineForPreviewTopBeforeFirstBlockIsLineOne(): void
    {
        $this->assertNear(1, $this->line(-5));
        $this->assertNear(1, $this->line(0));
    }

    public function testLineForPreviewTopInsideBlockInterpolates(): void
    {
        $this->assertNear(1.5, $this->line(10));
        $this->assertNear(1.95, $this->line(19));
        $this->assertNear(4, $this->line(150));
        $this->assertNear(4.5, $this->line(200));
        $this->assertNear(10.5, $this->line(415));
    }

    public function testLineForPreviewTopInBlockTopIsStartLine(): void
    {
        $this->assertNear(3, $this->line(50));
    }

    public function testLineForPreviewTopInGapIsNextBlockStart(): void
    {
        $this->assertNear(3, $this->line(30));
        $this->assertNear(10, $this->line(300));
    }

    public function testLineForPreviewTopBelowLastBlockIsLastEnd(): void
    {
        $this->assertNear(11, $this->line(430));
        $this->assertNear(11, $this->line(999));
    }

    public function testLineForPreviewTopInTallBlockVersusFewLines(): void
    {
        $this->assertNear(3, $this->line(40, self::TALL_BLOCKS), 'start of the tall block');
        $this->assertNear(23, $this->line(2040, self::TALL_BLOCKS), 'middle of the tall block');
    }

    public function testLineForPreviewTopEmptyBlocksIsNull(): void
    {
        $this->assertNull($this->line(100, []));
    }

    /** @return iterable<string, array{float}> */
    public static function roundTripLines(): iterable
    {
        yield 'first block' => [1.25];
        yield 'middle of block' => [3.7];
        yield 'late in block' => [4.9];
        yield 'short block' => [10.2];
    }

    #[DataProvider('roundTripLines')]
    public function testRoundTripInsideBlocksIsStable(float $line): void
    {
        $y = $this->top($line);
        $this->assertNear($line, $this->line((float) $y), "line $line via y=$y");
    }

    public function testScrollFractionIsScrollTopOverRange(): void
    {
        $this->assertNear(0.1, $this->call('scrollFraction', [50, 1000, 500]));
        $this->assertNear(1, $this->call('scrollFraction', [500, 1000, 500]));
        $this->assertNear(0.24, $this->call('scrollFraction', [120, 1000, 500]));
    }

    public function testScrollFractionClampsToZeroAndOne(): void
    {
        $this->assertNear(0, $this->call('scrollFraction', [-20, 1000, 500]));
        $this->assertNear(1, $this->call('scrollFraction', [9999, 1000, 500]));
    }

    public function testScrollFractionIsZeroWhenNothingScrolls(): void
    {
        $this->assertNear(0, $this->call('scrollFraction', [100, 300, 500]));
        $this->assertNear(0, $this->call('scrollFraction', [100, 500, 500]));
        $this->assertNear(0, $this->call('scrollFraction', [0, 0, 0]));
    }

    public function testScrollTopForFractionScalesToRange(): void
    {
        $this->assertNear(250, $this->call('scrollTopForFraction', [0.5, 1000, 500]));
        $this->assertNear(0, $this->call('scrollTopForFraction', [0, 1000, 500]));
        $this->assertNear(500, $this->call('scrollTopForFraction', [1, 1000, 500]));
    }

    public function testScrollTopForFractionClampsFraction(): void
    {
        $this->assertNear(500, $this->call('scrollTopForFraction', [1.5, 1000, 500]));
        $this->assertNear(0, $this->call('scrollTopForFraction', [-1, 1000, 500]));
    }

    public function testScrollTopForFractionIsZeroWhenNothingScrolls(): void
    {
        $this->assertNear(0, $this->call('scrollTopForFraction', [0.7, 300, 500]));
    }

    public function testFractionRoundTrip(): void
    {
        $fraction = $this->call('scrollFraction', [120, 1000, 500]);
        $this->assertNear(120, $this->call('scrollTopForFraction', [$fraction, 1000, 500]));
    }
}
