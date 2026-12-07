<?php

declare(strict_types=1);

namespace Notebook\LinkPreview;

/** Turns a downloaded picture into a small JPEG (GD): checks the real type and size first, drops metadata and transparency. */
final class ImageProcessor
{
    public const MAX_SOURCE_BYTES = 2 * 1024 * 1024;
    public const MAX_SIDE = 4096;
    public const MAX_PIXELS = 6_000_000;
    public const OUTPUT_WIDTH = 640;
    public const MAX_OUTPUT_BYTES = 200 * 1024;
    private const BACKGROUND = [30, 30, 30];
    private const QUALITIES = [82, 65, 45];

    /** A 16:9 JPEG (what the card shows), at most 640 px wide and 200 KB; null when the source is unusable. */
    public static function process(string $bytes): ?string
    {
        if ($bytes === '' || strlen($bytes) > self::MAX_SOURCE_BYTES) {
            return null;
        }
        $info = @getimagesizefromstring($bytes);
        if ($info === false || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_GIF, IMAGETYPE_WEBP], true)) {
            return null;
        }
        [$width, $height] = $info;
        if ($width < 1 || $height < 1 || $width > self::MAX_SIDE || $height > self::MAX_SIDE || $width * $height > self::MAX_PIXELS) {
            return null;
        }
        if (!self::fitsInMemory($width, $height)) {
            return null;
        }
        $source = @imagecreatefromstring($bytes);
        if ($source === false) {
            return null;
        }
        $targetWidth = min($width, self::OUTPUT_WIDTH);
        $targetHeight = max(1, (int) round($targetWidth * 9 / 16));
        // The part of the source with the card's 16:9 shape, centred.
        $cropWidth = min($width, (int) round($height * 16 / 9));
        $cropHeight = min($height, (int) round($width * 9 / 16));
        $canvas = imagecreatetruecolor($targetWidth, $targetHeight);
        if ($canvas === false) {
            return null;
        }
        $background = imagecolorallocate($canvas, ...self::BACKGROUND);
        if ($background === false) {
            return null;
        }
        imagefilledrectangle($canvas, 0, 0, $targetWidth, $targetHeight, $background);
        imagecopyresampled($canvas, $source, 0, 0, intdiv($width - $cropWidth, 2), intdiv($height - $cropHeight, 2), $targetWidth, $targetHeight, $cropWidth, $cropHeight);
        $jpeg = null;
        foreach (self::QUALITIES as $quality) {
            ob_start();
            $ok = imagejpeg($canvas, null, $quality);
            $jpeg = $ok ? (string) ob_get_clean() : (ob_end_clean() ? null : null);
            if ($jpeg !== null && strlen($jpeg) <= self::MAX_OUTPUT_BYTES) {
                return $jpeg;
            }
        }
        return null;
    }

    /** GD holds the decoded picture twice (raw and truecolor); refuse what the memory limit cannot take. */
    private static function fitsInMemory(int $width, int $height): bool
    {
        $limit = self::memoryLimit();
        if ($limit < 0) {
            return true;
        }
        $needed = $width * $height * 10 + 8 * 1024 * 1024;
        return $needed <= $limit - memory_get_usage();
    }

    private static function memoryLimit(): int
    {
        $value = trim((string) ini_get('memory_limit'));
        if ($value === '' || $value === '-1') {
            return -1;
        }
        $number = (int) $value;
        return match (strtolower(substr($value, -1))) {
            'g' => $number * 1024 ** 3,
            'm' => $number * 1024 ** 2,
            'k' => $number * 1024,
            default => $number,
        };
    }
}
