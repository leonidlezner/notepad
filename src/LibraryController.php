<?php

declare(strict_types=1);

namespace Notebook;

/** The user's Excalidraw library. The server checks the outer shape of the items, never what they draw. */
final class LibraryController
{
    private const MAX_ITEMS = 5000;

    public function __construct(private LibraryRepository $library)
    {
    }

    public function register(Router $router, ApiGuard $guard): void
    {
        $router->add('*', '/api/library/', $guard->route(['GET' => $this->show(...), 'PUT' => $this->replace(...)]));
    }

    private function show(Request $request, int $owner): Response
    {
        $stored = $this->library->find($owner);
        return new Response(200, '{"libraryItems":' . ($stored ?? '[]') . '}', ['Content-Type' => 'application/json']);
    }

    private function replace(Request $request, int $owner): Response
    {
        $items = $this->items($request->body());
        $json = json_encode($items, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $this->library->save($owner, $json);
        return new Response(200, '{"libraryItems":' . $json . '}', ['Content-Type' => 'application/json']);
    }

    /**
     * Decoded with objects kept as objects, so empty objects in an item survive the round trip.
     *
     * @return list<\stdClass>
     * @throws ValidationFailed
     */
    private function items(string $body): array
    {
        try {
            $data = json_decode($body, false, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new ValidationFailed('invalid JSON');
        }
        if (!$data instanceof \stdClass || !isset($data->libraryItems) || !is_array($data->libraryItems) || count($data->libraryItems) > self::MAX_ITEMS) {
            throw new ValidationFailed('libraryItems must be a list of at most ' . self::MAX_ITEMS . ' items');
        }
        $items = [];
        foreach ($data->libraryItems as $item) {
            if (!$item instanceof \stdClass || !isset($item->id) || !is_string($item->id) || !isset($item->elements) || !is_array($item->elements)) {
                throw new ValidationFailed('each library item needs a string id and a list of elements');
            }
            $items[] = $item;
        }
        return $items;
    }
}
