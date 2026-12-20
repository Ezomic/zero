<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Mail is full of text that is not valid UTF-8: a header in a charset nobody
 * declared, a body cut mid-character, the odd NUL byte. SQLite stores those
 * bytes as they come. PostgreSQL refuses the whole statement, which in the
 * sync means losing the message and everything after it in the run
 * (ZERO-149).
 *
 * Invalid sequences become "?" and NUL bytes are dropped, which is the most a
 * text column on PostgreSQL can hold of them. Valid text is returned as is.
 */
final class StorableText
{
    public static function clean(string $value): string
    {
        if (! mb_check_encoding($value, 'UTF-8')) {
            $value = mb_scrub($value, 'UTF-8');
        }

        return str_contains($value, "\0") ? str_replace("\0", '', $value) : $value;
    }

    public static function isClean(string $value): bool
    {
        return mb_check_encoding($value, 'UTF-8') && ! str_contains($value, "\0");
    }
}
