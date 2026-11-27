<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\Scheduling\BusyBlocksController;
use App\Http\Controllers\Api\V1\Scheduling\CancelPlanEventController;
use App\Http\Controllers\Api\V1\Scheduling\ConfirmSuggestionController;
use App\Http\Controllers\Api\V1\Scheduling\ListSuggestionsController;
use App\Http\Controllers\Api\V1\Scheduling\RespondToSuggestionController;
use App\Http\Controllers\Api\V1\Scheduling\SearchAvailabilityController;
use Illuminate\Support\Facades\Route;

// Scheduling (ADR 0008): device busy blocks, availability searches, suggested times, responses
// and the organiser's confirm. Its own file, like messages.php, because it is its own surface.
// See docs/scheduling-api.md for the request and response shapes.
Route::middleware('auth:sanctum')->group(function (): void {
    // The caller's own busy data. Not behind `verified`, like PATCH /me: it is the user's own
    // record and other members only ever see it folded into anonymous counts. The write is
    // throttled because each request can carry 1000 blocks.
    Route::get('/me/busy-blocks', [BusyBlocksController::class, 'show'])
        ->name('me.busy-blocks.show');
    Route::put('/me/busy-blocks', [BusyBlocksController::class, 'update'])
        ->middleware('throttle:busy-blocks-sync')
        ->name('me.busy-blocks.update');
    // Same limiter as the sync, on purpose: one budget for every write to the caller's busy data.
    Route::delete('/me/busy-blocks', [BusyBlocksController::class, 'destroy'])
        ->middleware('throttle:busy-blocks-sync')
        ->name('me.busy-blocks.destroy');

    // `verified`: replaces the suggestion list every member sees. Throttled: the one
    // CPU-bound endpoint in the API.
    Route::post('/plans/{plan}/availability-searches', SearchAvailabilityController::class)
        ->middleware(['verified', 'throttle:availability-search'])
        ->name('plans.availability-searches.store');

    // A read: no `verified`, no throttle.
    Route::get('/plans/{plan}/suggestions', ListSuggestionsController::class)
        ->name('plans.suggestions.index');

    // `verified`: a response changes the tally every member sees.
    Route::put('/plans/{plan}/suggestions/{suggestion}/response', RespondToSuggestionController::class)
        ->middleware('verified')
        ->name('plans.suggestions.response.update');

    // `verified`: confirming sets the Plan's time for every member.
    Route::post('/plans/{plan}/suggestions/{suggestion}/confirm', ConfirmSuggestionController::class)
        ->middleware('verified')
        ->name('plans.suggestions.confirm');

    // `verified`: cancelling un-sets the Plan's time for every member.
    Route::delete('/plans/{plan}/event', CancelPlanEventController::class)
        ->middleware('verified')
        ->name('plans.event.destroy');
});
