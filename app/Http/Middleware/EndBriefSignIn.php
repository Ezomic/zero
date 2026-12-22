<?php

namespace App\Http\Middleware;

use App\Support\BriefSignIn;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Ends a sign-in that was not meant to be kept once nobody has used it for a
 * while. The session's own lifetime cannot do this: an open tab keeps asking
 * for new mail, and each request renews it.
 */
class EndBriefSignIn
{
    /**
     * Requests a page makes by itself.
     */
    private const BACKGROUND = ['api/unread-count', 'api/new-emails', 'outgoing', 'broadcasting/auth'];

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $session = $request->session();

        if (! BriefSignIn::isActive($session) || ! Auth::guard('web')->check()) {
            return $next($request);
        }

        if (BriefSignIn::hasExpired($session)) {
            // This device only: logout() would also cycle the remember token
            // and sign out every browser that is being kept signed in.
            Auth::guard('web')->logoutCurrentDevice();
            $session->invalidate();
            $session->regenerateToken();
            $session->flash('status', 'You were signed out after '.BriefSignIn::limit().' without activity.');

            return $request->expectsJson()
                ? response()->json(['message' => 'Unauthenticated.'], Response::HTTP_UNAUTHORIZED)
                : redirect()->guest(route('login'));
        }

        if (! $request->is(...self::BACKGROUND)) {
            BriefSignIn::touch($session);
        }

        $response = $next($request);

        // Keeps mail out of the browser's cache; the service worker reads this
        // too and saves nothing for offline use.
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }
}
