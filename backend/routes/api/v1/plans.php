<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\Plans\AcceptInviteController;
use App\Http\Controllers\Api\V1\Plans\AddPlanMembersController;
use App\Http\Controllers\Api\V1\Plans\ArchivePlanController;
use App\Http\Controllers\Api\V1\Plans\CreatePlanController;
use App\Http\Controllers\Api\V1\Plans\DeletePlanController;
use App\Http\Controllers\Api\V1\Plans\GetPlanController;
use App\Http\Controllers\Api\V1\Plans\InvitePlanMemberController;
use App\Http\Controllers\Api\V1\Plans\ListPlanInvitesController;
use App\Http\Controllers\Api\V1\Plans\ListPlansController;
use App\Http\Controllers\Api\V1\Plans\PendingInvitationController;
use App\Http\Controllers\Api\V1\Plans\PlanActivityController;
use App\Http\Controllers\Api\V1\Plans\PlanMemberController;
use App\Http\Controllers\Api\V1\Plans\RevokeInviteController;
use App\Http\Controllers\Api\V1\Plans\SendSmsInvitesController;
use App\Http\Controllers\Api\V1\Plans\UpdatePlanController;
use Illuminate\Support\Facades\Route;

// EMAIL VERIFICATION GATES NO ROUTE IN THIS FILE. Spec §7.5 originally put the `verified`
// middleware on every Plan route that acts on another member or creates state other members
// see; that gate was removed so a new account can use the whole app straight after signing up.
// Verification is still sent on registration and still available (POST /auth/verify-email,
// POST /auth/email/verification-notification); clients show a non-blocking reminder instead.
// VerifiedGateTest reads the real route table and fails if `verified` reappears on any route.
Route::middleware('auth:sanctum')->group(function (): void {
    // Not throttled: an authenticated read of one's own membership list is not a surface
    // spec §13 limits.
    Route::get('/plans', ListPlansController::class)->name('plans.index');

    // throttle:plans-create. The order written here is cosmetic: Laravel sorts route middleware
    // by the Kernel's own $middlewarePriority (bootstrap/app.php never calls priority()), so
    // Authenticate:sanctum runs before ThrottleRequests - which is what lets the plans-create
    // closure key on $request->user(). Do not "override middleware priority to be safe" - an
    // empty or partial list would silently disable the ordering this depends on.
    Route::post('/plans', CreatePlanController::class)
        ->middleware('throttle:plans-create')
        ->name('plans.store');

    Route::get('/plans/{plan}', GetPlanController::class)->name('plans.show');

    Route::patch('/plans/{plan}', UpdatePlanController::class)
        ->name('plans.update');

    Route::post('/plans/{plan}/archive', ArchivePlanController::class)
        ->name('plans.archive');

    Route::delete('/plans/{plan}', DeletePlanController::class)
        ->name('plans.destroy');

    // Not throttled: §13.4 limits plans-create, plan-invites and invite-lookup only, and a read
    // scoped to one Plan's membership has no abuse shape worth a bucket.
    Route::get('/plans/{plan}/members', [PlanMemberController::class, 'index'])
        ->name('plans.members.index');

    // No per-route `auth:sanctum`: the enclosing group already applies it. Not throttled, for
    // the reason plans.members.index gives above.
    Route::patch('/plans/{plan}/members/{user}', [PlanMemberController::class, 'update'])
        ->name('plans.members.update');

    // One URI for both LeavePlan and RemoveMember (§8.3). No `throttle:`: §13.4 limits
    // plans-create, plan-invites and invite-lookup only.
    Route::delete('/plans/{plan}/members/{user}', [PlanMemberController::class, 'destroy'])
        ->name('plans.members.destroy');

    // NOT throttled (§13.4): the caller must already hold a 64-hex single-use invite, so
    // there is nothing to brute-force and nothing a second request would gain. Issuance is where
    // the limit belongs, and §13.2 puts it there.
    Route::post('/plans/{plan}/join', AcceptInviteController::class)
        ->name('plans.join');

    // Owner and Admin only (the role check is in the use case). Not throttled: nothing limits an
    // authenticated read behind a role check.
    Route::get('/plans/{plan}/invites', ListPlanInvitesController::class)
        ->name('plans.invites.index');

    // Not throttled: nothing limits a write behind a role check on a list already bounded by
    // the invite issuance limit.
    Route::delete('/plans/{plan}/invites/{invite}', RevokeInviteController::class)
        ->name('plans.invites.destroy');

    // Pending direct invitations, the organisers' side of POST /plans/{plan}/members
    // (backend/docs/people-groups-api.md). Not throttled, for plans.invites.index/destroy's
    // reason: nothing limits a read or a write behind a role check on a list already bounded
    // by the plan-invites issuance limit. {invitee} rather than {user}: every
    // {user} route resolves an active member (PlanMemberNotFound), and this one resolves a
    // pending invitation, with its own 404 body.
    Route::get('/plans/{plan}/invitations', [PendingInvitationController::class, 'index'])
        ->name('plans.invitations.index');
    Route::delete('/plans/{plan}/invitations/{invitee}', [PendingInvitationController::class, 'destroy'])
        ->name('plans.invitations.destroy');

    // No throttle: this is an authenticated read scoped to one Plan the caller is already a
    // member of, and spec §13's limited routes do not include it. ActivityFeedTest asserts that
    // GET is the only method published under this URI.
    Route::get('/plans/{plan}/activity', PlanActivityController::class)->name('plans.activity.index');
});

// Outside the `auth:sanctum` group above, as its own standalone Route::post() with its own
// middleware array: this task does not depend on another section's group structure, and
// appending it inside the group would apply `auth:sanctum` twice.
//
// Two measured consequences of route-level throttling, recorded so neither is rediscovered as
// a bug: ThrottleRequests::handleRequest() calls hit() before $next($request), so a request
// that goes on to 404 or 403 spends its plan-invites budget too, and any authenticated user can
// therefore exhaust any Plan's 20/hour bucket by POSTing here twenty times and taking the 404
// each time. §13 chose route-level throttling because none of these limits has "a success
// worth exempting".
//
// Not gated on email verification (see the note at the top of this file). Issuing an email
// invite sends mail to an address the inviter typed; the plan-invites throttle above is what
// bounds that.
Route::post('/plans/{plan}/invites', InvitePlanMemberController::class)
    ->middleware(['auth:sanctum', 'throttle:plan-invites'])
    ->name('plans.invites.store');

// Adding people (or a Group's people) the actor already shares a Plan with, without an invite
// link - backend/docs/people-groups-api.md. Each person gets a pending `invited` membership they
// must accept, so this is issuing invitations: the same throttle:plan-invites bucket as
// plans.invites.store, so the link, email and direct channels share one budget per
// user and per Plan. Standalone, like plans.invites.store, so it carries its own auth:sanctum.
Route::post('/plans/{plan}/members', AddPlanMembersController::class)
    ->middleware(['auth:sanctum', 'throttle:plan-invites'])
    ->name('plans.members.store');

// Texting an invite link to people who are not on Tandem yet (phone contacts). It mints the
// same invites as plans.invites.store, so it spends the same throttle:plan-invites request
// budget; the limits that count MESSAGES rather than requests - per sender, per Plan and per
// number - are SmsInviteRateLimiter's, applied inside the use case. Standalone, like the two
// routes above, so it carries its own auth:sanctum.
Route::post('/plans/{plan}/invites/sms', SendSmsInvitesController::class)
    ->middleware(['auth:sanctum', 'throttle:plan-invites'])
    ->name('plans.invites.sms.store');
