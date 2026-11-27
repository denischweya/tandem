<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\People\ListPeopleController;
use Illuminate\Support\Facades\Route;

// People and Groups (backend/docs/people-groups-api.md).
//
// None of these is behind `verified`. Spec §7.5 gates actions that act on another member's
// behalf or create state other members see. People is a read. A Group is private to its owner
// - nobody else can see it exists, including the people in it - so its writes create no state
// anyone else sees. The one write in this feature that does reach other
// people, POST /plans/{plan}/members, is in plans.php and is gated.
Route::middleware('auth:sanctum')->group(function (): void {
    Route::get('/people', ListPeopleController::class)->name('people.index');
});
