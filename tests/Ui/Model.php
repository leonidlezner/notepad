<?php

declare(strict_types=1);

namespace Notebook\Tests\Ui;

use PDO;

/**
 * A tiny stand-in for ORM calls used by the UI tests: create(), get(), filter(), count(), values(),
 * save(), delete(), refreshFromDb(). Lookups are named arguments, e.g. Note::filter(folder: $folder).
 * Foreign keys (owner, folder, parent) accept a model, a user, an id or null.
 */
abstract class Model
{
    public string $id;

    protected bool $persisted = false;

    /** @var list<string> */
    protected const COLUMNS = [];

    abstract protected static function table(): string;

    abstract protected static function ordering(): string;

    /** @return array<string, mixed> column => value (without id) */
    abstract protected function values(): array;

    /** @param array<string, mixed> $row */
    abstract protected function fill(array $row): void;

    protected static function idOf(mixed $value): mixed
    {
        if ($value instanceof self) {
            return $value->id;
        }
        if ($value instanceof User) {
            return $value->id;
        }
        return $value;
    }

    /** @param array<string, mixed> $lookups */
    private static function where(array $lookups): array
    {
        $clauses = [];
        $params = [];
        foreach ($lookups as $key => $value) {
            if ($key === 'binned') {
                $clauses[] = $value ? '`deleted_at` IS NOT NULL' : '`deleted_at` IS NULL';
                continue;
            }
            $column = match ($key) {
                'pk' => 'id',
                'owner', 'folder', 'parent' => $key . '_id',
                default => $key,
            };
            if (str_ends_with($column, '_id') || $column === 'id') {
                $value = self::idOf($value);
            }
            if ($value === null) {
                $clauses[] = "`$column` IS NULL";
            } else {
                $clauses[] = "`$column` = ?";
                $params[] = $value;
            }
        }
        return [$clauses === [] ? '' : ' WHERE ' . implode(' AND ', $clauses), $params];
    }

    /** @return list<static> */
    public static function filter(mixed ...$lookups): array
    {
        [$where, $params] = self::where($lookups);
        $stmt = Db::pdo()->prepare('SELECT * FROM `' . static::table() . '`' . $where . ' ORDER BY ' . static::ordering());
        $stmt->execute($params);
        $objects = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $object = new static();
            $object->persisted = true;
            $object->id = $row['id'];
            $object->fill($row);
            $objects[] = $object;
        }
        return $objects;
    }

    public static function get(mixed ...$lookups): static
    {
        $objects = static::filter(...$lookups);
        if (count($objects) !== 1) {
            throw new \RuntimeException(sprintf('%s matching %s returned %d objects', static::class, json_encode($lookups), count($objects)));
        }
        return $objects[0];
    }

    public static function count(mixed ...$lookups): int
    {
        [$where, $params] = self::where($lookups);
        $stmt = Db::pdo()->prepare('SELECT COUNT(*) FROM `' . static::table() . '`' . $where);
        $stmt->execute($params);
        return (int) $stmt->fetchColumn();
    }

    /** @return list<mixed> */
    public static function column(string $field, mixed ...$lookups): array
    {
        return array_map(static fn (self $o) => $o->{$field}, static::filter(...$lookups));
    }

    public function save(): void
    {
        $values = $this->values();
        $now = Db::nowUtc();
        if (!$this->persisted) {
            $this->id = Db::uuid();
            if (in_array('created_at', static::COLUMNS, true)) {
                $values['created_at'] = $now;
            }
            if (in_array('updated_at', static::COLUMNS, true)) {
                $values['updated_at'] = $now;
            }
            $columns = array_merge(['id'], array_keys($values));
            $stmt = Db::pdo()->prepare(sprintf(
                'INSERT INTO `%s` (%s) VALUES (%s)',
                static::table(),
                implode(', ', array_map(static fn ($c) => "`$c`", $columns)),
                implode(', ', array_fill(0, count($columns), '?')),
            ));
            $stmt->execute(array_merge([$this->id], array_values($values)));
            $this->persisted = true;
            $this->refreshFromDb();
            return;
        }
        if (in_array('updated_at', static::COLUMNS, true)) {
            $values['updated_at'] = $now;
        }
        $stmt = Db::pdo()->prepare(sprintf(
            'UPDATE `%s` SET %s WHERE id = ?',
            static::table(),
            implode(', ', array_map(static fn ($c) => "`$c` = ?", array_keys($values))),
        ));
        $stmt->execute(array_merge(array_values($values), [$this->id]));
        $this->refreshFromDb();
    }

    public function delete(): void
    {
        Db::pdo()->prepare('DELETE FROM `' . static::table() . '` WHERE id = ?')->execute([$this->id]);
        $this->persisted = false;
    }

    public function refreshFromDb(): void
    {
        $stmt = Db::pdo()->prepare('SELECT * FROM `' . static::table() . '` WHERE id = ?');
        $stmt->execute([$this->id]);
        $this->fill($stmt->fetch(PDO::FETCH_ASSOC));
    }
}
