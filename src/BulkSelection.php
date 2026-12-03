<?php

declare(strict_types=1);

namespace Notebook;

/** What a bulk request really acts on: selected items that are not inside another selected folder. */
final class BulkSelection
{
    /**
     * @param list<string> $folders top-level selected folder ids
     * @param array<string, ?string> $notes top-level selected notes, id => folder id
     * @param list<string> $selectedFolderIds every requested folder id
     */
    public function __construct(
        public readonly array $folders,
        public readonly array $notes,
        public readonly array $selectedFolderIds,
    ) {
    }

    /**
     * @param array<string, ?string> $foundNotes the requested notes that exist and belong to the user, id => folder id
     * @param list<string> $folderIds
     * @param list<string> $noteIds
     * @throws NotFound when any requested item is missing or not the user's
     */
    public static function resolve(FolderGraph $graph, array $foundNotes, array $folderIds, array $noteIds): self
    {
        foreach ($folderIds as $id) {
            if (!$graph->has($id)) {
                throw new NotFound();
            }
        }
        foreach ($noteIds as $id) {
            if (!array_key_exists($id, $foundNotes)) {
                throw new NotFound();
            }
        }
        $notes = [];
        foreach ($noteIds as $id) {
            if (!$graph->isInsideAny($foundNotes[$id], $folderIds)) {
                $notes[$id] = $foundNotes[$id];
            }
        }
        return new self($graph->topLevel($folderIds), $notes, $folderIds);
    }
}
