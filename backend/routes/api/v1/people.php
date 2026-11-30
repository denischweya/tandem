<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\Groups\GroupController;
use App\Http\Controllers\Api\V1\Groups\GroupMemberController;
use App\Http\Controllers\Api\V1\Groups\PlanInvitationController;
use App\Http\Controllers\Api\V1\People\ListPeopleController;
use Illuminate\Support\Facades\Route;

// People, Groups and direct plan invitations (backend/docs/people-groups-api.md).
//
// None of these is gated on email verification - no route in the API is (see plans.php).
Route::middleware('auth:sanctum')->group(function (): void {
    Route::get('/people', ListPeopleController::class)->name('people.index');

    Route::get('/groups', [GroupController::class, 'index'])->name('groups.index');

    // throttle:groups-write on the two Group writes that insert rows; see AppServiceProvider.
    Route::post('/groups', [GroupController::class, 'store'])
        ->middleware('throttle:groups-write')
        ->name('groups.store');

    Route::get('/groups/{group}', [GroupController::class, 'show'])->name('groups.show');
    Route::patch('/groups/{group}', [GroupController::class, 'update'])->name('groups.update');
    Route::delete('/groups/{group}', [GroupController::class, 'destroy'])->name('groups.destroy');

    Route::post('/groups/{group}/members', [GroupMemberController::class, 'store'])
        ->middleware('throttle:groups-write')
        ->name('groups.members.store');

    Route::delete('/groups/{group}/members/{user}', [GroupMemberController::class, 'destroy'])
        ->name('groups.members.destroy');

    Route::get('/invitations', [PlanInvitationController::class, 'index'])->name('invitations.index');
    Route::post('/invitations/{plan}/accept', [PlanInvitationController::class, 'accept'])->name('invitations.accept');
    Route::post('/invitations/{plan}/decline', [PlanInvitationController::class, 'decline'])->name('invitations.decline');
});
