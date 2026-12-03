<?php

declare(strict_types=1);

namespace Notebook;

/** Runs an `IN (...)` query over a long id list in chunks, so the placeholder count stays small. */
trait ChunkedIds
{
    private const CHUNK = 500;

    /**
     * @param list<string> $ids
     * @param callable(string, list<string>): mixed $run receives the placeholders ("?,?,?") and the ids of one chunk
     */
    private function inChunks(array $ids, callable $run): void
    {
        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            $run(implode(',', array_fill(0, count($chunk), '?')), $chunk);
        }
    }
}
