<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\Auth\ForgotPasswordController;
use App\Http\Controllers\Api\V1\Auth\LoginController;
use App\Http\Controllers\Api\V1\Auth\LogoutController;
use App\Http\Controllers\Api\V1\Auth\OAuthSignInController;
use App\Http\Controllers\Api\V1\Auth\RefreshController;
use App\Http\Controllers\Api\V1\Auth\RegisterController;
use App\Http\Controllers\Api\V1\Auth\ResendVerificationEmailController;
use App\Http\Controllers\Api\V1\Auth\ResetPasswordController;
use App\Http\Controllers\Api\V1\Auth\VerifyEmailController;
use Illuminate\Support\Facades\Route;

Route::post('/auth/register', RegisterController::class)
    ->middleware('throttle:auth-register')
    ->name('auth.register');

// No throttle middleware: spec §8.2 counts login's two limits by failed attempt, not by
// request, and middleware decides before the controller runs - before this request's
// outcome is known. LoginRateLimiter is applied from inside Login::execute() instead; see
// its docblock.
Route::post('/auth/login', LoginController::class)
    ->name('auth.login');

// No throttle: the signature already bounds who can call this usefully, and a rate limit
// keyed on IP would lock out everyone behind a shared NAT who clicks a link at the same time.
Route::post('/auth/verify-email', VerifyEmailController::class)
    ->name('auth.verify-email');

// Authenticated and NOT `verified`: an unverified user is the only one who needs it. Throttled
// per user by request (1/minute and 6/hour) - every request that passes sends a real email, so
// the request is the thing to count, as for forgot-password. Already-verified callers spend an
// attempt too, which costs them nothing they need.
Route::post('/auth/email/verification-notification', ResendVerificationEmailController::class)
    ->middleware(['auth:sanctum', 'throttle:auth-verification-notification'])
    ->name('auth.verification-notification');

// Unauthenticated, deliberately: the whole point is that the access token has expired. The
// refresh token is the credential, and replay detection is the protection.
Route::post('/auth/refresh', RefreshController::class)->name('auth.refresh');

Route::post('/auth/logout', LogoutController::class)
    ->middleware('auth:sanctum')
    ->name('auth.logout');

// §8.2's forgot-password row counts requests, not failures (unlike login - see the comment
// above), so route-level throttle: is correct here, unlike for /auth/login.
Route::post('/auth/forgot-password', ForgotPasswordController::class)
    ->middleware('throttle:auth-forgot-password')
    ->name('auth.forgot-password');

// No throttle: the token itself is the credential (single-use, expiring, bound to one
// email), and a route-level limit here would rate-limit someone correctly typing a new
// password after a typo, not an attacker - who is already rate-limited at issuance.
Route::post('/auth/reset-password', ResetPasswordController::class)
    ->name('auth.reset-password');

// Sign in with Google / Apple (blueprint §66, ADR 0008). {provider} binds to the OAuthProvider
// enum, so anything but apple|google is a 404 before the controller runs.
//
// No throttle middleware, for login's reason above: blueprint §92 limits OAuth, and like
// login it counts REFUSED attempts, which only the use case can see - OAuthRateLimiter is
// applied from inside OAuthSignIn::execute().
Route::post('/auth/oauth/{provider}', OAuthSignInController::class)
    ->name('auth.oauth');
