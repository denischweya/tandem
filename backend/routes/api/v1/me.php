<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\MeController;
use App\Http\Controllers\Api\V1\OAuthIdentityController;
use Illuminate\Support\Facades\Route;

Route::middleware('auth:sanctum')->group(function (): void {
    Route::get('/me', [MeController::class, 'show'])->name('me.show');
    Route::patch('/me', [MeController::class, 'update'])->name('me.update');

    // Never gate this on email verification: App Store Review Guideline 5.1.1(v) requires
    // in-app account deletion for any app that offers account creation, and an account whose
    // email was never verified is exactly the one most likely to want deleting.
    Route::delete('/me', [MeController::class, 'destroy'])->name('me.destroy');

    // Linked Google/Apple accounts (ADR 0008). Not throttled: an
    // authenticated read or delete of one's own rows has no abuse shape worth a bucket.
    Route::get('/me/identities', [OAuthIdentityController::class, 'index'])->name('me.identities.index');
    Route::delete('/me/identities/{provider}', [OAuthIdentityController::class, 'destroy'])
        ->name('me.identities.destroy');
});
