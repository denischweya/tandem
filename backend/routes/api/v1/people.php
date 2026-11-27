<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\Groups\GroupController;
use App\Http\Controllers\Api\V1\Groups\GroupMemberController;
use App\Http\Controllers\Api\V1\Groups\PlanInvitationController;
use App\Http\Controllers\Api\V1\People\ListPeopleController;
use Illuminate\Support\Facades\Route;

// People, Groups and direct plan invitations (backend/docs/people-groups-api.md).
//
// None of these is behind `verified`. Spec §7.5 gates actions that act on another member's
// behalf or create state other members see. People is a read. A Group is private to its owner
// - nobody else can see it exists, including the people in it - so its writes create no state
// anyone else sees. Accepting or declining an invitation is the invitee answering a question
// someone else asked, the same reasoning plans.join records. The one write in this feature
// that does reach other people, POST /plans/{plan}/members, is in plans.php and is gated.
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
