<?php

declare(strict_types=1);

namespace Notebook;

use Notebook\LinkPreview\ImageProcessor;
use Notebook\LinkPreview\ImageRepository;
use Notebook\LinkPreview\LinkUrl;
use Notebook\LinkPreview\PageFetcher;
use Notebook\LinkPreview\PageParser;
use Throwable;

/** The link preview of a feed entry (ADR 0015): POST /api/link-preview/ and the stored images under /api/link-preview/image/<id>/. */
final class LinkPreviewController
{
    public function __construct(private PageFetcher $fetcher, private LinkPreviewLimiter $limiter, private ImageRepository $images)
    {
    }

    public function register(Router $router, ApiGuard $guard): void
    {
        $router->add('*', '/api/link-preview/', $guard->route(['POST' => $this->preview(...)]));
        $router->add('*', '/api/link-preview/image/{id}/', $guard->route(['GET' => $this->image(...)]));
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
        try {
            $this->images->deleteUnused($owner);
        } catch (Throwable $error) {
            error_log((string) $error);
        }
        $deadline = microtime(true) + PageFetcher::TIMEOUT;
        $page = $this->fetcher->fetch($url, $deadline);
        $parsed = $page === null ? null : PageParser::parse($page['html'], $page['url']);
        if ($parsed === null || $parsed['title'] === '') {
            return Response::json(['title' => '', 'description' => '', 'site' => '', 'image' => '']);
        }
        return Response::json([
            'title' => $parsed['title'],
            'description' => $parsed['description'],
            'site' => $parsed['site'],
            'image' => $this->storeImage($owner, $parsed['image'], $deadline),
        ]);
    }

    private function storeImage(int $owner, string $imageUrl, float $deadline): string
    {
        if ($imageUrl === '') {
            return '';
        }
        try {
            $bytes = $this->fetcher->fetchImage($imageUrl, $deadline);
            $jpeg = $bytes === null ? null : ImageProcessor::process($bytes);
            return $jpeg === null ? '' : ($this->images->store($owner, 'image/jpeg', $jpeg) ?? '');
        } catch (Throwable $error) {
            error_log((string) $error);
            return '';
        }
    }

    /** @param array<string, string> $params */
    private function image(Request $request, int $owner, array $params): Response
    {
        $image = $this->images->find($owner, strtolower($params['id'] ?? ''));
        if ($image === null) {
            throw new NotFound();
        }
        return new Response(200, $image['data'], [
            'Content-Type' => $image['mime'],
            'Cache-Control' => 'private, max-age=31536000, immutable',
        ]);
    }
}
