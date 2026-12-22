<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Support\BriefSignIn;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Thijssensoftware\IdClient\Http\Controllers\SsoController;

/**
 * The ID package always asks for a remember-me cookie. These two take the
 * place of its routes to carry the choice made on the login page through ID.
 */
class IdSignInController extends Controller
{
    public function redirect(Request $request, SsoController $sso): mixed
    {
        $request->session()->put(BriefSignIn::KEEP_CHOICE, $request->boolean('keep'));

        return $sso->redirect();
    }

    public function callback(Request $request, SsoController $sso): RedirectResponse
    {
        $response = $sso->callback();

        if ($request->session()->pull(BriefSignIn::KEEP_CHOICE) !== true) {
            BriefSignIn::start($request->session());
        }

        return $response;
    }
}
