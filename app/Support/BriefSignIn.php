<?php

namespace App\Support;

use Carbon\CarbonInterval;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Cookie;

/**
 * A sign-in without "Keep me signed in": no remember-me cookie, nothing saved
 * for offline use, and an end after a time without activity. A session without
 * the marker is one that is kept.
 */
class BriefSignIn
{
    /**
     * What was chosen on the login page, held while the sign-in is under way.
     */
    public const KEEP_CHOICE = 'sign_in.keep';

    private const LAST_ACTIVE = 'sign_in.last_active';

    public static function start(Session $session): void
    {
        $session->put(self::LAST_ACTIVE, now()->getTimestamp());

        // Forgotten rather than merely not set: ID's callback has always
        // queued one by now, and an earlier sign-in may have left one.
        $guard = Auth::guard('web');
        Cookie::queue(Cookie::forget($guard->getRecallerName()));
    }

    public static function clear(Session $session): void
    {
        $session->forget(self::LAST_ACTIVE);
    }

    public static function isActive(Session $session): bool
    {
        return $session->has(self::LAST_ACTIVE);
    }

    public static function touch(Session $session): void
    {
        $session->put(self::LAST_ACTIVE, now()->getTimestamp());
    }

    public static function hasExpired(Session $session): bool
    {
        $lastActive = $session->get(self::LAST_ACTIVE);

        return is_int($lastActive) && now()->getTimestamp() - $lastActive >= self::minutes() * 60;
    }

    public static function limit(): string
    {
        return CarbonInterval::minutes(self::minutes())->cascade()->forHumans();
    }

    private static function minutes(): int
    {
        return Config::integer('session.lifetime');
    }
}
