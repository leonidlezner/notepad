<?php

declare(strict_types=1);

namespace Notebook;

/** Validation of decoded JSON request data. Failures throw ValidationFailed. */
final class Input
{
    public const MAX_NAME_LENGTH = 255;
    public const MAX_BULK_ITEMS = 1000;

    /**
     * @param array<string, mixed> $data
     */
    public static function text(array $data, string $key, ?int $maxLength = null): string
    {
        $value = array_key_exists($key, $data) ? $data[$key] : '';
        if (!is_string($value)) {
            throw new ValidationFailed("$key must be a string");
        }
        if ($maxLength !== null) {
            $value = trim($value);
            if (mb_strlen($value) > $maxLength) {
                throw new ValidationFailed("$key must be at most $maxLength characters");
            }
        }
        return $value;
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function uuid(array $data, string $key): ?string
    {
        $value = $data[$key] ?? null;
        if ($value === null || $value === '') {
            return null;
        }
        if (!Uuid::isValid($value)) {
            throw new ValidationFailed("$key must be a valid id");
        }
        return strtolower($value);
    }

    /**
     * @param array<string, mixed> $data
     * @return array{0: list<string>, 1: list<string>} folder ids and note ids, without duplicates
     */
    public static function items(array $data): array
    {
        $items = $data['items'] ?? null;
        if (!is_array($items) || $items === [] || !array_is_list($items) || count($items) > self::MAX_BULK_ITEMS) {
            throw new ValidationFailed('items must be a list of 1 to ' . self::MAX_BULK_ITEMS . ' entries');
        }
        $folders = [];
        $notes = [];
        foreach ($items as $item) {
            if (!is_array($item) || !in_array($item['type'] ?? null, ['folder', 'note'], true)) {
                throw new ValidationFailed('each item needs a type of folder or note');
            }
            if (!Uuid::isValid($item['id'] ?? null)) {
                throw new ValidationFailed('each item needs a valid id');
            }
            $id = strtolower($item['id']);
            if ($item['type'] === 'folder') {
                $folders[$id] = true;
            } else {
                $notes[$id] = true;
            }
        }
        return [array_keys($folders), array_keys($notes)];
    }
}
