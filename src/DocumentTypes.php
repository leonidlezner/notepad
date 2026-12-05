<?php

declare(strict_types=1);

namespace Notebook;

/** The kinds of document a note row can hold. The server only checks the body's outer shape, never the content. */
final class DocumentTypes
{
    public const MARKDOWN = 'markdown';
    public const EXCALIDRAW = 'excalidraw';
    public const ALL = [self::MARKDOWN, self::EXCALIDRAW];

    /** @throws ValidationFailed */
    public static function check(mixed $value): string
    {
        if (!is_string($value) || !in_array($value, self::ALL, true)) {
            throw new ValidationFailed('type must be one of: ' . implode(', ', self::ALL));
        }
        return $value;
    }

    /** @throws ValidationFailed when the body is not valid for the type */
    public static function checkBody(string $type, string $body): void
    {
        if ($type !== self::EXCALIDRAW || $body === '') {
            return;
        }
        $scene = json_decode($body, true);
        if (!is_array($scene) || array_is_list($scene) || ($scene['type'] ?? null) !== self::EXCALIDRAW) {
            throw new ValidationFailed('body must be an Excalidraw scene (a JSON object with type "excalidraw") or empty');
        }
    }
}
