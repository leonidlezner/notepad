<?php

declare(strict_types=1);

namespace Notebook\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Contract of the pure module public/static/notes/js/youtube.js: youtubeId(url) returns the 11-character video id of a
 * YouTube link (watch, shorts, embed, youtu.be; youtube.com, www., m., music.), or null. Run with node, as ScrollMapTest.
 * A missing module or a failing node is a test failure here, never a silent null.
 */
final class YoutubeIdTest extends TestCase
{
    private const MODULE = __DIR__ . '/../public/static/notes/js/youtube.js';
    private const ID = 'dQw4w9WgXcQ';

    private static ?bool $nodeAvailable = null;

    private function youtubeId(string $url): mixed
    {
        if (!self::nodeAvailable()) {
            self::markTestSkipped('node is not installed');
        }
        $this->assertFileExists(self::MODULE, 'youtube.js must exist');
        $code = <<<'JS'
        import * as m from 'file://__MODULE__';
        let input = '';
        process.stdin.setEncoding('utf8');
        process.stdin.on('data', (d) => { input += d; });
        process.stdin.on('end', () => {
          const { url } = JSON.parse(input);
          process.stdout.write(JSON.stringify(m.youtubeId(url) ?? null));
        });
        JS;
        $code = str_replace('__MODULE__', self::MODULE, $code);
        $process = proc_open(
            ['node', '--input-type=module', '-e', $code],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        $this->assertIsResource($process);
        fwrite($pipes[0], (string) json_encode(['url' => $url]));
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);
        $this->assertSame(0, $exit, "node failed: $stderr");
        return json_decode((string) $stdout, true, 512, JSON_THROW_ON_ERROR);
    }

    private static function nodeAvailable(): bool
    {
        if (self::$nodeAvailable === null) {
            $output = [];
            exec('node --version 2>/dev/null', $output, $code);
            self::$nodeAvailable = $code === 0;
        }
        return self::$nodeAvailable;
    }

    /** @return iterable<string, array{0: string}> */
    public static function validLinks(): iterable
    {
        yield 'short link' => ['https://youtu.be/' . self::ID];
        yield 'short link with start time' => ['https://youtu.be/' . self::ID . '?t=42'];
        yield 'short link with hash' => ['https://youtu.be/' . self::ID . '#t=10'];
        yield 'short link with tracking' => ['https://youtu.be/' . self::ID . '?si=abc123'];
        yield 'watch' => ['https://www.youtube.com/watch?v=' . self::ID];
        yield 'watch without www' => ['https://youtube.com/watch?v=' . self::ID];
        yield 'watch with start time' => ['https://www.youtube.com/watch?v=' . self::ID . '&t=42s'];
        yield 'watch with v not first' => ['https://m.youtube.com/watch?feature=share&v=' . self::ID];
        yield 'mobile' => ['https://m.youtube.com/watch?v=' . self::ID];
        yield 'music' => ['https://music.youtube.com/watch?v=' . self::ID];
        yield 'shorts' => ['https://www.youtube.com/shorts/' . self::ID];
        yield 'embed' => ['https://www.youtube.com/embed/' . self::ID];
        yield 'embed with query' => ['https://www.youtube.com/embed/' . self::ID . '?start=5'];
        yield 'upper case scheme and host' => ['HTTPS://WWW.YOUTUBE.COM/watch?v=' . self::ID];
        yield 'http' => ['http://youtu.be/' . self::ID];
    }

    #[DataProvider('validLinks')]
    public function testYoutubeLinksGiveTheVideoId(string $url): void
    {
        $this->assertSame(self::ID, $this->youtubeId($url));
    }

    public function testVideoIdMayContainDashAndUnderscore(): void
    {
        $this->assertSame('abc-_DEF123', $this->youtubeId('https://youtu.be/abc-_DEF123'));
    }

    /** @return iterable<string, array{0: string}> */
    public static function otherLinks(): iterable
    {
        yield 'empty' => [''];
        yield 'not a url' => ['not a url'];
        yield 'short id (10 characters)' => ['https://youtu.be/dQw4w9WgXc'];
        yield 'long id (12 characters)' => ['https://youtu.be/dQw4w9WgXcQQ'];
        yield 'id with a bang' => ['https://youtube.com/watch?v=dQw4w9WgXcQ!'];
        yield 'short link without id' => ['https://youtu.be/'];
        yield 'watch without v' => ['https://www.youtube.com/watch'];
        yield 'watch with empty v' => ['https://www.youtube.com/watch?v='];
        yield 'channel page' => ['https://www.youtube.com/channel/UC1234567890'];
        yield 'handle page' => ['https://www.youtube.com/@channel'];
        yield 'user page' => ['https://www.youtube.com/user/somebody'];
        yield 'playlist only' => ['https://www.youtube.com/playlist?list=PL123'];
        yield 'lookalike suffix' => ['https://youtube.com.evil.example/watch?v=' . self::ID];
        yield 'lookalike prefix' => ['https://evil-youtube.com/watch?v=' . self::ID];
        yield 'youtube as a path' => ['https://evil.example/youtube.com/watch?v=' . self::ID];
        yield 'youtube in a query' => ['https://evil.example/?u=https://youtu.be/' . self::ID];
        yield 'youtu.be lookalike' => ['http://youtu.be.evil.example/' . self::ID];
        yield 'credentials host trick' => ['https://youtube.com@evil.example/watch?v=' . self::ID];
        yield 'credentials on a youtube host' => ['https://user:pass@youtu.be/' . self::ID];
        yield 'nocookie domain' => ['https://youtube-nocookie.com/embed/' . self::ID];
        yield 'javascript' => ['javascript:alert(1)'];
        yield 'javascript on a youtube path' => ['javascript://youtube.com/%0Aalert(1)'];
        yield 'ftp' => ['ftp://youtube.com/watch?v=' . self::ID];
        yield 'data' => ['data:text/html,<script>youtube.com/watch?v=' . self::ID . '</script>'];
    }

    #[DataProvider('otherLinks')]
    public function testOtherLinksGiveNull(string $url): void
    {
        $this->assertNull($this->youtubeId($url));
    }
}
