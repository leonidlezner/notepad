<?php

declare(strict_types=1);

namespace Notebook;

use Notebook\LinkPreview\LinkUrl;
use Notebook\LinkPreview\PageFetcher;
use Notebook\LinkPreview\PageParser;

/** POST /api/link-preview/: title, description and site name of the page behind a URL (ADR 0015). */
final class LinkPreviewController
{
    public function __construct(private PageFetcher $fetcher, private LinkPreviewLimiter $limiter)
    {
    }

    public function register(Router $router, ApiGuard $guard): void
    {
        $router->add('*', '/api/link-preview/', $guard->route(['POST' => $this->preview(...)]));
    }

    private function preview(Request $request, int $owner): Response
    {
        $data = ApiGuard::body($request);
        $url = $data['url'] ?? null;
        if (!is_string($url) || LinkUrl::parse($url) === null) {
            throw new ValidationFailed('url must be an absolute http(s) address of at most ' . LinkUrl::MAX_LENGTH . ' characters on port 80 or 443, without credentials');
        }
        if (!$this->limiter->allow($owner)) {
            return Response::json(['error' => 'too many link previews, try again in a minute'], 429);
        }
        $page = $this->fetcher->fetch($url);
        $preview = $page === null ? ['title' => '', 'description' => '', 'site' => ''] : PageParser::parse($page['html'], $page['url']);
        return Response::json($preview);
    }
}
