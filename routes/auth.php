<?php

use App\Http\Controllers\Auth\AuthenticatedSessionController;
use App\Http\Controllers\Auth\DevLoginController;
use App\Http\Controllers\Auth\IdSignInController;
use App\Http\Controllers\Auth\LoginCodeController;
use App\Http\Controllers\Auth\SecurityConfirmationController;
use Illuminate\Support\Facades\Route;

// The same addresses and names as the ID package's own routes, which these
// replace: app routes are registered after a package's.
Route::get('auth/sso/redirect', [IdSignInController::class, 'redirect'])->name('sso.redirect');
Route::get('auth/sso/callback', [IdSignInController::class, 'callback'])->name('sso.callback');

Route::middleware('guest')->group(function () {
    Route::get('login', [AuthenticatedSessionController::class, 'create'])
        ->name('login');

    Route::post('login/code', [LoginCodeController::class, 'send'])
        ->name('login.code.send')
        ->middleware('throttle:login');

    Route::get('login/code', [LoginCodeController::class, 'show'])
        ->name('login.code.challenge');

    Route::post('login/code/verify', [LoginCodeController::class, 'verify'])
        ->name('login.code.verify')
        ->middleware('throttle:login');

    if (app()->environment('local')) {
        Route::post('dev-login', [DevLoginController::class, 'store'])
            ->name('dev-login');
    }
});

Route::middleware('auth')->group(function () {
    Route::post('logout', [AuthenticatedSessionController::class, 'destroy'])
        ->name('logout');

    Route::get('confirm-password', [SecurityConfirmationController::class, 'show'])
        ->name('password.confirm');

    Route::post('confirm-password/send', [SecurityConfirmationController::class, 'send'])
        ->name('password.confirm.send')
        ->middleware('throttle:login');

    Route::post('confirm-password', [SecurityConfirmationController::class, 'verify'])
        ->name('password.confirm.verify')
        ->middleware('throttle:login');
});
