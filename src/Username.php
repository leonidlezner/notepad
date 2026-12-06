<?php

declare(strict_types=1);

namespace Notebook;

final class Username
{
    public const MAX_LENGTH = 150;

    /**
     * Returns the username without surrounding whitespace, or null when it breaks the rule:
     * valid UTF-8, 1 to 150 characters and no control, format (zero-width), unassigned or private-use characters.
     *
     * MySQL's collation ignores many of those characters when comparing, so a padded name could match another
     * account while skipping the login rate limit.
     */
    public static function normalize(string $raw): ?string
    {
        if (!mb_check_encoding($raw, 'UTF-8')) {
            return null;
        }
        $name = preg_replace('/(?:^\s+)|(?:\s+$)/u', '', $raw);
        if ($name === null || $name === '' || mb_strlen($name) > self::MAX_LENGTH) {
            return null;
        }
        // \p{C} also covers the whitespace controls (tab, newline), which are only allowed at the edges.
        if (preg_match('/\p{C}/u', $name) === 1) {
            return null;
        }
        return $name;
    }
}
