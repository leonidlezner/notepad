<?php

declare(strict_types=1);

namespace Notebook\Tests\LinkPreview;

use Notebook\LinkPreview\ImageProcessor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * ImageProcessor::process(bytes): ?string turns a downloaded image into a JPEG of at most 640 px wide (cropped to 16:9,
 * no upscaling), without metadata, transparency flattened onto a dark background. Only real JPEG, PNG, GIF (first frame)
 * and WebP data is accepted (detected by content); SVG, HTML, empty, corrupt or truncated data, sources above 2 MB and
 * dimensions above 4096 px give null. All fixtures are made with GD here: no binary files in the repo.
 */
final class ImageProcessorTest extends TestCase
{
    private const MAX_SOURCE = 2 * 1024 * 1024;

    private static function canvas(int $width, int $height, array $rgb = [255, 0, 0]): mixed
    {
        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, imagecolorallocate($image, ...$rgb));
        return $image;
    }

    private static function png(int $width, int $height, array $rgb = [255, 0, 0]): string
    {
        ob_start();
        imagepng(self::canvas($width, $height, $rgb));
        return (string) ob_get_clean();
    }

    private static function transparentPng(int $width, int $height): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagesavealpha($image, true);
        imagealphablending($image, false);
        imagefill($image, 0, 0, imagecolorallocatealpha($image, 255, 0, 0, 127));
        ob_start();
        imagepng($image);
        return (string) ob_get_clean();
    }

    private static function jpeg(int $width, int $height): string
    {
        ob_start();
        imagejpeg(self::canvas($width, $height), null, 92);
        return (string) ob_get_clean();
    }

    private static function gif(int $width, int $height): string
    {
        ob_start();
        imagegif(self::canvas($width, $height));
        return (string) ob_get_clean();
    }

    private static function webp(int $width, int $height): string
    {
        ob_start();
        imagewebp(self::canvas($width, $height));
        return (string) ob_get_clean();
    }

    /** A PNG that declares the given size and carries no pixel data: the dimensions are all a decoder would need to allocate. */
    private static function pngDeclaring(int $width, int $height): string
    {
        $chunk = static fn (string $type, string $data): string => pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
        $header = pack('NN', $width, $height) . "\x08\x02\x00\x00\x00";
        return "\x89PNG\r\n\x1a\n" . $chunk('IHDR', $header) . $chunk('IEND', '');
    }

    /** @return array{int, int, int} width, height, the GD image type constant */
    private static function sizeOf(string $bytes): array
    {
        $size = getimagesizefromstring($bytes);
        self::assertIsArray($size, 'the output is an image');
        return [$size[0], $size[1], $size[2]];
    }

    /** @return array{int, int, int} red, green, blue of the centre pixel */
    private static function centrePixel(string $jpeg): array
    {
        $image = imagecreatefromstring($jpeg);
        $colour = imagecolorsforindex($image, imagecolorat($image, (int) (imagesx($image) / 2), (int) (imagesy($image) / 2)));
        return [$colour['red'], $colour['green'], $colour['blue']];
    }

    private function processed(string $bytes): string
    {
        $output = ImageProcessor::process($bytes);
        $this->assertIsString($output, 'the image is accepted');
        return $output;
    }

    public function testOutputIsAJpeg(): void
    {
        $output = $this->processed(self::png(40, 30));

        $this->assertSame("\xFF\xD8\xFF", substr($output, 0, 3));
        $this->assertSame(IMAGETYPE_JPEG, self::sizeOf($output)[2]);
    }

    public function testWideImageIsScaledToSixHundredForty(): void
    {
        [$width, $height] = self::sizeOf($this->processed(self::png(1200, 600)));

        $this->assertSame(640, $width);
        $this->assertSame(360, $height, 'cropped to the 16:9 shape of the card');
    }

    public function testTallImageIsCroppedToSixteenByNine(): void
    {
        [$width, $height] = self::sizeOf($this->processed(self::png(1280, 2000)));

        $this->assertSame(640, $width);
        $this->assertSame(360, $height);
    }

    public function testImageNarrowerThanSixHundredFortyIsNotUpscaled(): void
    {
        [$width, $height] = self::sizeOf($this->processed(self::png(300, 200)));

        $this->assertSame([300, 169], [$width, $height], 'not upscaled, 16:9');
    }

    /** @return iterable<string, array{0: string}> */
    public static function acceptedFormats(): iterable
    {
        yield 'jpeg' => ['jpeg'];
        yield 'png' => ['png'];
        yield 'gif, first frame' => ['gif'];
        yield 'webp' => ['webp'];
    }

    #[DataProvider('acceptedFormats')]
    public function testJpegPngGifAndWebpAreAccepted(string $format): void
    {
        $source = match ($format) {
            'jpeg' => self::jpeg(64, 48),
            'png' => self::png(64, 48),
            'gif' => self::gif(64, 48),
            'webp' => self::webp(64, 48),
        };

        $this->assertSame([64, 36, IMAGETYPE_JPEG], self::sizeOf($this->processed($source)));
    }

    public function testGifColoursSurviveTheConversion(): void
    {
        $output = $this->processed(self::gif(16, 16));

        [$red, $green, $blue] = self::centrePixel($output);
        $this->assertGreaterThan(200, $red);
        $this->assertLessThan(80, $green);
        $this->assertLessThan(80, $blue);
    }

    public function testTransparentPngIsFlattenedOntoADarkBackground(): void
    {
        $output = $this->processed(self::transparentPng(16, 16));

        [$red, $green, $blue] = self::centrePixel($output);
        $this->assertLessThan(90, max($red, $green, $blue), 'dark card colour, not white and not the red of the transparent pixels');
    }

    public function testMetadataIsNotInTheOutput(): void
    {
        $jpeg = self::jpeg(64, 48);
        $exif = "\xFF\xE1" . pack('n', 2 + 6 + 9) . "Exif\0\0MARKERXYZ";
        $withExif = substr($jpeg, 0, 2) . $exif . substr($jpeg, 2);

        $output = $this->processed($withExif);

        $this->assertStringNotContainsString('MARKERXYZ', $output);
        $this->assertStringNotContainsString('Exif', $output);
    }

    /** @return iterable<string, array{0: string}> */
    public static function notImages(): iterable
    {
        yield 'svg' => ['<?xml version="1.0"?><svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"><rect width="10" height="10"/></svg>'];
        yield 'html' => ['<!doctype html><html><body><img src=x></body></html>'];
        yield 'empty' => [''];
        yield 'plain text' => ['just some text, not an image at all'];
        yield 'json' => ['{"type":"image"}'];
        yield 'png signature only' => ["\x89PNG\r\n\x1a\n"];
        yield 'gif header only' => ['GIF89a'];
        yield 'random bytes' => [str_repeat("\x9c\x01\xfe", 200)];
    }

    #[DataProvider('notImages')]
    public function testNonImagesGiveNull(string $bytes): void
    {
        $this->assertNull(ImageProcessor::process($bytes));
    }

    public function testTruncatedImageGivesNull(): void
    {
        $png = self::png(200, 200);

        $this->assertNull(ImageProcessor::process(substr($png, 0, intdiv(strlen($png), 2))));
    }

    public function testCorruptImageDataGivesNull(): void
    {
        $png = self::png(64, 64);
        $corrupt = substr($png, 0, 33) . str_repeat("\x00\xff\x13", intdiv(strlen($png) - 33, 3) + 1);

        $this->assertNull(ImageProcessor::process($corrupt));
    }

    public function testNoisyImageStaysUnderTwoHundredKilobytes(): void
    {
        $image = imagecreatetruecolor(640, 1200);
        $state = 2463534242;
        $next = static function () use (&$state): int {
            $state ^= ($state << 13) & 0xFFFFFFFF;
            $state ^= $state >> 17;
            $state ^= ($state << 5) & 0xFFFFFFFF;
            return $state & 0xFF;
        };
        for ($y = 0; $y < 1200; $y += 2) {
            for ($x = 0; $x < 640; $x += 2) {
                imagefilledrectangle($image, $x, $y, $x + 1, $y + 1, imagecolorallocate($image, $next(), $next(), $next()));
            }
        }
        ob_start();
        imagepng($image);
        $png = (string) ob_get_clean();

        $output = ImageProcessor::process($png);

        $this->assertTrue($output === null || strlen($output) <= 200 * 1024, 'output is small or refused');
    }

    public function testMoreThanSixMillionPixelsIsRefusedBeforeDecoding(): void
    {
        $this->assertNull(ImageProcessor::process(self::pngDeclaring(4000, 2000)));
    }

    public function testSourceAboveTwoMegabytesIsRefused(): void
    {
        $bytes = self::png(10, 10) . str_repeat("\0", self::MAX_SOURCE);

        $this->assertNull(ImageProcessor::process($bytes));
    }

    public function testSourceOfExactlyTwoMegabytesIsAccepted(): void
    {
        $png = self::png(10, 10);
        $bytes = $png . str_repeat("\0", self::MAX_SOURCE - strlen($png));

        $this->assertSame(self::MAX_SOURCE, strlen($bytes));
        $this->assertIsString(ImageProcessor::process($bytes));
    }

    /** @return iterable<string, array{0: int, 1: int}> */
    public static function oversizedDimensions(): iterable
    {
        yield 'above 4096 both' => [5000, 5000];
        yield 'wide' => [4097, 1];
        yield 'tall' => [1, 4097];
        yield 'huge declared size' => [100000, 100000];
        yield 'maximum declared size' => [0x7FFFFFFF, 0x7FFFFFFF];
    }

    #[DataProvider('oversizedDimensions')]
    public function testDimensionsAboveFourThousandNinetySixAreRefused(int $width, int $height): void
    {
        $this->assertNull(ImageProcessor::process(self::pngDeclaring($width, $height)));
    }
}
