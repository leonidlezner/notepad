<?php

declare(strict_types=1);

namespace Notebook;

/** The JSON shapes the API returns for database rows. */
final class Presenter
{
    /**
     * @return array<string, mixed>
     *
     * @param array<string, mixed> $row
     */
    public static function folder(array $row): array
    {
        return ['id' => $row['id'], 'name' => $row['name'], 'parent' => $row['parent_id']];
    }

    /**
     * @return array<string, mixed>
     *
     * @param array<string, mixed> $row
     */
    public static function noteSummary(array $row): array
    {
        return ['id' => $row['id'], 'title' => $row['title'], 'folder' => $row['folder_id'], 'type' => $row['type']];
    }

    /**
     * @return array<string, mixed>
     *
     * @param array<string, mixed> $row
     */
    public static function note(array $row): array
    {
        return self::noteSummary($row) + ['body' => $row['body'], 'updated_at' => self::timestamp($row['updated_at'])];
    }

    /**
     * @return array<string, mixed>
     *
     * @param array<string, mixed> $row
     */
    public static function binFolder(array $row): array
    {
        return self::folder($row) + ['deleted_at' => self::timestamp($row['deleted_at'])];
    }

    /**
     * @return array<string, mixed>
     *
     * @param array<string, mixed> $row
     */
    public static function binNoteSummary(array $row): array
    {
        return self::noteSummary($row) + ['deleted_at' => self::timestamp($row['deleted_at'])];
    }

    /**
     * @return array<string, mixed>
     *
     * @param array<string, mixed> $row
     */
    public static function binNote(array $row): array
    {
        return self::note($row) + ['deleted_at' => self::timestamp($row['deleted_at'])];
    }

    /** MySQL DATETIME(6) (UTC) to ISO 8601 with microseconds. The conflict check compares this exact string. */
    public static function timestamp(string $dbValue): string
    {
        return str_replace(' ', 'T', $dbValue) . '+00:00';
    }
}
