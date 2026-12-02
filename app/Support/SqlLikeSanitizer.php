<?php

declare(strict_types=1);

namespace App\Support;

final class SqlLikeSanitizer
{
    /**
     * Escape SQL LIKE wildcard characters (\, %, _).
     */
    public static function escape(string $term): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term);
    }

    /**
     * Escape and wrap a term for a contains LIKE clause (%term%).
     */
    public static function contains(string $term): string
    {
        return '%'.self::escape($term).'%';
    }

    /**
     * Escape and wrap a term for a prefix LIKE clause (term%).
     */
    public static function prefix(string $term): string
    {
        return self::escape($term).'%';
    }
}
