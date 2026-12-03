<?php

declare(strict_types=1);

namespace Notebook;

final class TreeController
{
    public function __construct(private FolderRepository $folders, private NoteRepository $notes)
    {
    }

    public function register(Router $router, ApiGuard $guard): void
    {
        $router->add('*', '/api/tree/', $guard->route(['GET' => $this->show(...)]));
    }

    private function show(Request $request, int $owner): Response
    {
        return Response::json([
            'folders' => array_map(Presenter::folder(...), $this->folders->all($owner)),
            'notes' => array_map(Presenter::noteSummary(...), $this->notes->all($owner)),
        ]);
    }
}
