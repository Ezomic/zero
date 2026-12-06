<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * The zone the user reads and types times in, narrowed to a string.
 *
 * Storage stays UTC (app.timezone); every user-facing time goes through
 * here so a view never formats a raw UTC value and shows it an hour off
 * (ZERO-142).
 */
final class AppTimezone
{
    public static function display(): string
    {
        $timezone = config('app.display_timezone');

        return is_string($timezone) && $timezone !== '' ? $timezone : 'UTC';
    }

    public static function local(?CarbonInterface $at): ?CarbonImmutable
    {
        return $at === null ? null : CarbonImmutable::instance($at)->setTimezone(self::display());
    }

    public static function now(): CarbonImmutable
    {
        return CarbonImmutable::now(self::display());
    }
}
