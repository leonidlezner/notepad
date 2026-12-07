<?php

declare(strict_types=1);

namespace Notebook\LinkPreview;

/** Title, description, site name and image URL of an HTML page (social tags only), as plain text. Tolerant of broken HTML (no DOM parser). */
final class PageParser
{
    private const MAX_TITLE = 200;
    private const MAX_DESCRIPTION = 400;

    /** @return array{title: string, description: string, site: string, image: string} */
    public static function parse(string $html, string $pageUrl): array
    {
        $html = mb_check_encoding($html, 'UTF-8') ? $html : mb_convert_encoding($html, 'UTF-8', 'ISO-8859-1');
        $meta = [];
        if (preg_match_all('/<meta\b[^>]*>/i', $html, $tags) > 0) {
            foreach ($tags[0] as $tag) {
                $attributes = self::attributes($tag);
                $key = strtolower($attributes['property'] ?? $attributes['name'] ?? '');
                $value = self::clean($attributes['content'] ?? '');
                if ($key !== '' && $value !== '' && !isset($meta[$key])) {
                    $meta[$key] = $value;
                }
            }
        }
        $host = strtolower((string) parse_url($pageUrl, PHP_URL_HOST));
        $twitterSite = ltrim($meta['twitter:site'] ?? '', '@');
        $image = $meta['og:image'] ?? $meta['twitter:image'] ?? '';
        $image = $image === '' ? '' : (LinkUrl::resolve($pageUrl, $image) ?? '');
        return [
            'title' => mb_substr($meta['og:title'] ?? $meta['twitter:title'] ?? '', 0, self::MAX_TITLE),
            'description' => mb_substr($meta['og:description'] ?? $meta['twitter:description'] ?? $meta['description'] ?? '', 0, self::MAX_DESCRIPTION),
            'site' => $meta['og:site_name'] ?? ($twitterSite !== '' ? $twitterSite : (str_starts_with($host, 'www.') ? substr($host, 4) : $host)),
            'image' => LinkUrl::parse($image) === null ? '' : $image,
        ];
    }

    /** @return array<string, string> */
    private static function attributes(string $tag): array
    {
        $attributes = [];
        preg_match_all('/([a-zA-Z_:][-a-zA-Z0-9_:.]*)\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'>]+))/', $tag, $pairs, PREG_SET_ORDER);
        foreach ($pairs as $pair) {
            $name = strtolower($pair[1]);
            if (!isset($attributes[$name])) {
                $value = '';
                foreach ([2, 3, 4] as $group) {
                    $value = ($pair[$group] ?? '') !== '' ? $pair[$group] : $value;
                }
                $attributes[$name] = $value;
            }
        }
        return $attributes;
    }

    private static function clean(string $text): string
    {
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = (string) preg_replace('#<(script|style)\b.*?(?:</\1\s*>|$)#is', ' ', $text);
        $text = (string) preg_replace('#<!--.*?(?:-->|$)|</?[a-zA-Z][^>]*>?#s', ' ', $text);
        $text = mb_convert_encoding($text, 'UTF-8', 'UTF-8');
        $text = (string) preg_replace('/[\x00-\x1f\x7f]/', ' ', $text);
        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }
}
