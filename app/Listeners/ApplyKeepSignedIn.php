<?php

namespace App\Listeners;

use App\Support\BriefSignIn;
use Illuminate\Auth\Events\Login;
use Illuminate\Contracts\Session\Session;

/**
 * Covers every way in. A visit restored by the remember-me cookie fires this
 * too, as remembered, so it stays a kept one.
 */
class ApplyKeepSignedIn
{
    public function __construct(private readonly Session $session) {}

    public function handle(Login $event): void
    {
        if ($event->remember) {
            BriefSignIn::clear($this->session);
        } else {
            BriefSignIn::start($this->session);
        }
    }
}
