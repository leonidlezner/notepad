<?php

declare(strict_types=1);

namespace Notebook;

final class SecurityHeaders
{
    private const CSP = "default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; connect-src 'self' https://libraries.excalidraw.com; "
        . "object-src 'none'; base-uri 'none'; frame-ancestors 'none'; form-action 'self'; frame-src https://www.youtube-nocookie.com";

    public static function apply(Response $response, bool $secure = false): Response
    {
        $response = $response
            ->withHeader('X-Frame-Options', 'DENY')
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('Referrer-Policy', 'same-origin')
            ->withHeader('Content-Security-Policy', self::CSP);
        return $secure
            ? $response->withHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains')
            : $response;
    }
}
