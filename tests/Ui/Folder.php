<?php

declare(strict_types=1);

namespace Notebook\Tests\Ui;

final class Folder extends Model
{
    protected const COLUMNS = ['owner_id', 'parent_id', 'name', 'created_at'];

    public int $ownerId = 0;
    public ?string $parentId = null;
    public string $name = '';
    public ?string $createdAt = null;
    public ?string $deletedAt = null;

    public static function create(User|int $owner, string $name, self|string|null $parent = null, ?string $deletedAt = null): self
    {
        $folder = new self();
        $folder->ownerId = $owner instanceof User ? $owner->id : $owner;
        $folder->name = $name;
        $folder->parentId = $parent instanceof self ? $parent->id : $parent;
        $folder->deletedAt = $deletedAt;
        $folder->save();
        return $folder;
    }

    public function parent(): ?self
    {
        return $this->parentId === null ? null : self::get(pk: $this->parentId);
    }

    public function setParent(?self $parent): void
    {
        $this->parentId = $parent?->id;
    }

    protected static function table(): string
    {
        return 'folders';
    }

    protected static function ordering(): string
    {
        return 'name, created_at';
    }

    protected function values(): array
    {
        return ['owner_id' => $this->ownerId, 'parent_id' => $this->parentId, 'name' => $this->name, 'deleted_at' => $this->deletedAt];
    }

    protected function fill(array $row): void
    {
        $this->ownerId = (int) $row['owner_id'];
        $this->parentId = $row['parent_id'];
        $this->name = $row['name'];
        $this->createdAt = $row['created_at'];
        $this->deletedAt = $row['deleted_at'];
    }
}
