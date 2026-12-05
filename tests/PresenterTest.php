<?php

declare(strict_types=1);

namespace Notebook\Tests;

use Notebook\Presenter;
use PHPUnit\Framework\TestCase;

final class PresenterTest extends TestCase
{
    private const ID = '0b8f4f2e-6c1a-4d3b-9e8f-1a2b3c4d5e6f';
    private const PARENT = '7c9e6679-7425-40de-944b-e07fc1f90ae7';

    public function testFolderMapsParentIdToParent(): void
    {
        $json = Presenter::folder(['id' => self::ID, 'name' => 'Work', 'parent_id' => self::PARENT, 'owner_id' => 1]);

        $this->assertSame(['id' => self::ID, 'name' => 'Work', 'parent' => self::PARENT], $json);
    }

    public function testFolderWithoutParentHasNullParent(): void
    {
        $this->assertSame(
            ['id' => self::ID, 'name' => 'Top', 'parent' => null],
            Presenter::folder(['id' => self::ID, 'name' => 'Top', 'parent_id' => null]),
        );
    }

    public function testNoteSummaryMapsFolderIdToFolder(): void
    {
        $json = Presenter::noteSummary(['id' => self::ID, 'title' => 'Ideas', 'folder_id' => self::PARENT, 'type' => 'excalidraw', 'body' => 'secret']);

        $this->assertSame(['id' => self::ID, 'title' => 'Ideas', 'folder' => self::PARENT, 'type' => 'excalidraw'], $json);
    }

    public function testNoteAddsBodyAndFormattedUpdatedAt(): void
    {
        $json = Presenter::note([
            'id' => self::ID,
            'title' => 'Ideas',
            'folder_id' => null,
            'type' => 'markdown',
            'body' => "line one\nline two",
            'updated_at' => '2026-12-02 21:44:16.123456',
        ]);

        $this->assertSame([
            'id' => self::ID,
            'title' => 'Ideas',
            'folder' => null,
            'type' => 'markdown',
            'body' => "line one\nline two",
            'updated_at' => '2026-12-02T21:44:16.123456+00:00',
        ], $json);
    }

    public function testTimestampConvertsDatabaseValueToIsoWithUtcOffset(): void
    {
        $this->assertSame('2026-12-02T21:44:16.123456+00:00', Presenter::timestamp('2026-12-02 21:44:16.123456'));
    }
}
