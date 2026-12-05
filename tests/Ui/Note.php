<?php

declare(strict_types=1);

namespace Notebook\Tests\Ui;

final class Note extends Model
{
    protected const COLUMNS = ['owner_id', 'folder_id', 'title', 'body', 'type', 'created_at', 'updated_at'];

    public int $ownerId = 0;
    public ?string $folderId = null;
    public string $title = 'Untitled';
    public string $body = '';
    public string $type = 'markdown';
    public ?string $createdAt = null;
    public ?string $updatedAt = null;
    public ?string $deletedAt = null;

    public static function create(User|int $owner, string $title = 'Untitled', string $body = '', Folder|string|null $folder = null, ?string $deletedAt = null, string $type = 'markdown'): self
    {
        $note = new self();
        $note->ownerId = $owner instanceof User ? $owner->id : $owner;
        $note->title = $title;
        $note->body = $body;
        $note->type = $type;
        $note->folderId = $folder instanceof Folder ? $folder->id : $folder;
        $note->deletedAt = $deletedAt;
        $note->save();
        return $note;
    }

    public function folder(): ?Folder
    {
        return $this->folderId === null ? null : Folder::get(pk: $this->folderId);
    }

    protected static function table(): string
    {
        return 'notes';
    }

    protected static function ordering(): string
    {
        return 'title, created_at';
    }

    protected function values(): array
    {
        return [
            'owner_id' => $this->ownerId,
            'folder_id' => $this->folderId,
            'title' => $this->title,
            'body' => $this->body,
            'type' => $this->type,
            'deleted_at' => $this->deletedAt,
        ];
    }

    protected function fill(array $row): void
    {
        $this->ownerId = (int) $row['owner_id'];
        $this->folderId = $row['folder_id'];
        $this->title = $row['title'];
        $this->body = $row['body'];
        $this->type = $row['type'];
        $this->createdAt = $row['created_at'];
        $this->updatedAt = $row['updated_at'];
        $this->deletedAt = $row['deleted_at'];
    }
}
