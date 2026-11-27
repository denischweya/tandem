<?php

use App\Application\Auth\InvalidCredentials;
use App\Application\Auth\InvalidPasswordResetToken;
use App\Application\Auth\InvalidRefreshToken;
use App\Application\Auth\LastSignInMethod;
use App\Application\Auth\OAuthAccountUnavailable;
use App\Application\Auth\OAuthEmailMissing;
use App\Application\Auth\OAuthEmailNotVerified;
use App\Application\Auth\OAuthIdentityNotLinked;
use App\Application\Auth\UnknownOAuthProvider;
use App\Application\Groups\GroupLimitReached;
use App\Application\Groups\GroupMemberNotFound;
use App\Application\Groups\GroupNotFound;
use App\Application\Plans\ActorEmailNotVerified;
use App\Application\Plans\InvitationNotFound;
use App\Application\Plans\InviteNotUsable;
use App\Application\Plans\NotMessageAuthor;
use App\Application\Plans\OwnerCannotLeave;
use App\Application\Plans\OwnerInviteNotAcceptable;
use App\Application\Plans\PlanInviteNotFound;
use App\Application\Plans\PlanMemberNotFound;
use App\Application\Plans\PlanMessageNotFound;
use App\Application\Plans\PlanNotEditable;
use App\Application\Plans\PlanNotInvitable;
use App\Application\Plans\PlanNotVisible;
use App\Application\Scheduling\AvailabilitySuggestionNotFound;
use App\Http\Controllers\Api\V1\HealthController;
use App\Http\Middleware\ForceJsonResponses;
use App\Infrastructure\Auth\OAuth\InvalidIdToken;
use App\Infrastructure\Auth\OAuth\OAuthProviderUnavailable;
use Illuminate\Auth\Middleware\EnsureEmailIsVerified;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: null,
        then: function (): void {
            // Operational endpoints answer at the root: the test asserts /health,
            // not /api/v1/health. Monitoring should not have to know the API version.
            Route::middleware('api')->group(__DIR__.'/../routes/api/v1/ops.php');

            // ...and liveness ALSO answers under the API prefix, for deployments where the web
            // app owns /health on a shared domain and only /api/* reaches this host. Liveness
            // only: readiness names internal dependencies and stays at the root, off the
            // public API surface. Same controller, same body.
            Route::prefix('api/v1')
                ->middleware('api')
                ->get('/health', [HealthController::class, 'live'])
                ->name('api.health');

            Route::prefix('api/v1')
                ->middleware('api')
                ->group(function (): void {
                    require __DIR__.'/../routes/api/v1/auth.php';
                    require __DIR__.'/../routes/api/v1/me.php';
                    require __DIR__.'/../routes/api/v1/plans.php';
                    require __DIR__.'/../routes/api/v1/invites.php';
                    require __DIR__.'/../routes/api/v1/messages.php';
                    require __DIR__.'/../routes/api/v1/scheduling.php';
                    require __DIR__.'/../routes/api/v1/people.php';
                });
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Registered as an alias so a route can declare `verified`. Laravel's
        // EnsureEmailIsVerified redirects to a named route for web requests; for a JSON
        // request it aborts 403, which is the only path this API takes - every request under
        // api/* is forced to ask for JSON by ForceJsonResponses, registered just below.
        $middleware->alias(['verified' => EnsureEmailIsVerified::class]);

        // Every api/* request is treated as asking for JSON, whatever its Accept header says -
        // see the middleware's docblock for the two 500s this closes. Prepended so it runs
        // before anything else in the global stack can consult expectsJson().
        $middleware->prepend(ForceJsonResponses::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        // Expected control flow on a public auth surface, not application errors: a wrong
        // password, a stale refresh token and a dead password-reset link all happen at a
        // rate that scales with traffic, not with bugs. Left reportable, every one of them
        // was logged at ERROR level on the same channel this wave's Log::warning() security
        // lines (replay detection, exhausted chain walks, ...) now use - burying the signal
        // under noise that outscales it. tests/Feature/Auth/RefreshChainTest.php had to
        // filter captured logs down to the `security.` prefix to work around exactly this.
        // The render() handlers below are untouched: dontReport() only stops the log write,
        // never the HTTP response.
        $exceptions->dontReport([
            InvalidCredentials::class,
            InvalidRefreshToken::class,
            InvalidPasswordResetToken::class,
            // A non-member probing a Plan id, and a client acting on a Plan it can no longer
            // see, are expected control flow on an authenticated surface: the volume scales
            // with traffic, not with bugs, and reporting them at ERROR drowns the Log::warning()
            // security lines on the same channel.
            PlanNotVisible::class,
            // A client acting on a Plan that was archived while its screen was open. Expected
            // control flow, and its volume scales with traffic rather than with bugs.
            PlanNotEditable::class,
            // An owner or admin naming a {user} who is not an active member of the Plan - a
            // stale client, a removed member, a mistyped id. Expected control flow on the same
            // argument as the entries above, and the only one of the three Plan exceptions that
            // is reachable by a caller who HAS already proved they can see the Plan.
            PlanMemberNotFound::class,
            // An owner tapping "leave" on their own Plan - the one refusal in this wave with an
            // actionable body, which is itself evidence that users try it. Expected control flow
            // on the same argument as the entries above, and reporting it at ERROR would bury the
            // Log::warning() security lines on the same channel.
            OwnerCannotLeave::class,
            // An unverified actor removing another member. Exactly as expected as every
            // EnsureEmailIsVerified refusal on the gated routes, which Laravel never reports
            // either - this one differs only in living in the Application layer, so it would
            // otherwise be the one `verified` refusal in the API that logged at ERROR.
            ActorEmailNotVerified::class,
            // Every stale, revoked or mistyped invite link - unknown, malformed, expired,
            // revoked, already accepted, or for a Plan that is no longer active - reaches this
            // at a rate that scales with traffic, not with bugs. Listed alongside the other
            // expected control-flow refusals above, for the same reason each of them is.
            InviteNotUsable::class,
            // An owner or admin attempting to invite someone to a Plan whose visibility is
            // private. Expected control flow on the same argument as the entries above, and
            // its volume scales with traffic rather than with bugs.
            PlanNotInvitable::class,
            // A revoke of an {invite} that is malformed, unknown, or belongs to a different
            // Plan - a client acting on stale state, same argument as PlanMemberNotFound above.
            // Appended here rather than placed in step with the render() closure below: nothing
            // in this file relates the two lists' orders to each other, so there is no ordering
            // to preserve.
            PlanInviteNotFound::class,
            // A malformed {message}, an unknown message id, or one belonging to a different
            // Plan than the one named in the route - a client acting on stale chat state,
            // same argument as PlanMemberNotFound and PlanInviteNotFound above.
            PlanMessageNotFound::class,
            // A malformed, unknown, other-Plan or superseded {suggestion} - a client acting on a
            // stale suggestion list, same argument as PlanMessageNotFound above.
            AvailabilitySuggestionNotFound::class,
            // People and groups: a Group id that is not the caller's, a member who is not in the
            // Group, an invitation that is not (or no longer) pending, and an owner at the Group
            // cap. All expected control flow at a rate that scales with traffic.
            GroupNotFound::class,
            GroupMemberNotFound::class,
            InvitationNotFound::class,
            GroupLimitReached::class,
            // OAuth sign-in refusals (ADR 0008): an expired or replayed ID token, an
            // unverified-email collision, a closed account's address, a provider with no email,
            // an unlink that would lock the account out, an unlink of a provider never linked.
            // Expected control flow on a public auth surface, the same argument as
            // InvalidCredentials. OAuthSignIn writes its own info-level line for a refused
            // token, with the reason and without the token.
            InvalidIdToken::class,
            OAuthEmailNotVerified::class,
            OAuthAccountUnavailable::class,
            OAuthEmailMissing::class,
            LastSignInMethod::class,
            OAuthIdentityNotLinked::class,
            UnknownOAuthProvider::class,
        ]);

        $exceptions->render(fn (InvalidCredentials $e) => new JsonResponse(
            ['message' => 'These credentials do not match our records.'],
            401,
        ));

        // One body for unknown, expired, revoked and replayed - see InvalidRefreshToken.
        // Distinguishing them here would tell an attacker holding a captured token whether
        // their replay was detected, and tells a legitimate client nothing it can act on.
        $exceptions->render(fn (InvalidRefreshToken $e) => new JsonResponse(
            ['message' => 'The refresh token is not valid.'],
            401,
        ));

        // 422, not 401: this is a form submission with a bad field (the token), not a failed
        // authentication attempt. One body for unknown, used, expired and wrong-email - see
        // InvalidPasswordResetToken.
        $exceptions->render(fn (InvalidPasswordResetToken $e) => new JsonResponse([
            'message' => 'This password reset link is no longer valid. Request a new one.',
            'errors' => ['token' => ['This password reset link is no longer valid. Request a new one.']],
        ], 422));

        // One body for a malformed {plan}, an unknown Plan, a non-canonical-case (uppercase)
        // spelling of a well-formed uuid, an actor with no plan_members row, and an actor whose
        // row's status does not grant access - see PlanNotVisible. 404 and not 403 because a
        // 403 confirms the Plan exists, and that confirmation is available to anyone with a
        // guessed id (spec §8.1). Encoded compactly, like the three closures above: Laravel's
        // own handler pretty-prints, so a 404 arriving from the router instead of from here
        // would differ in whitespace as well as in text.
        $exceptions->render(fn (PlanNotVisible $e) => new JsonResponse(
            ['message' => 'Plan not found.'],
            404,
        ));

        // A precise message, unlike PlanNotVisible's deliberately vague one, and the ordering is
        // what makes it safe: findVisibleTo() runs first in every use case, so this is only ever
        // reachable by a caller who has already proved they can see the Plan and holds the role
        // for the action. There is nothing left to disclose at that point, and "That person is
        // not a member of this Plan" says nothing about whether the id names a real user. A
        // single vague body for both would have been safe too, and worse: an owner who can
        // plainly see their own Plan being told "Plan not found" is the kind of refusal blueprint
        // §135 exists to prevent. Encoded compactly, like every closure above.
        $exceptions->render(fn (PlanMemberNotFound $e) => new JsonResponse(
            ['message' => 'That person is not a member of this Plan.'],
            404,
        ));

        // 409, not 403 and not 404: the refusal is about the Plan's STATE, so the owner of an
        // archived Plan is refused exactly as a member is, and a 404 would contradict the 200
        // the same path still answers for GET. Encoded compactly like the closures above.
        $exceptions->render(fn (PlanNotEditable $e) => new JsonResponse(
            ['message' => 'This Plan has been archived.'],
            409,
        ));

        // 403 with its own body, not Laravel's generic one, because this is the one refusal in
        // the wave that has an exit - see OwnerCannotLeave. A render() closure and not a bare
        // AuthorizationException: that class overwrites the message with its own default,
        // "This action is unauthorized.", and the actionable sentence is the whole point.
        // Encoded compactly like every closure above.
        $exceptions->render(fn (OwnerCannotLeave $e) => new JsonResponse(
            ['message' => 'Transfer ownership or archive this Plan before leaving it.'],
            403,
        ));

        // The same status and the same message EnsureEmailIsVerified produces, so that the one
        // route whose `verified` gate lives in the Application layer (spec §8.3's DELETE, which
        // is two use cases on one URI) is indistinguishable from the routes where the middleware
        // does it. The only difference is whitespace - the middleware's abort(403, ...) goes
        // through Handler::prepareJsonResponse(), which encodes with JSON_PRETTY_PRINT, while
        // this closure encodes compactly - and no JSON client and no test assertion in this
        // suite can see it, because both decode.
        $exceptions->render(fn (ActorEmailNotVerified $e) => new JsonResponse(
            ['message' => 'Your email address is not verified.'],
            403,
        ));

        // One body for an unknown token, a malformed one, an expired one, a revoked one, one
        // already accepted, one issued for a different Plan, and one whose Plan is no longer
        // active - see InviteNotUsable. 404 rather than 422 because the accept-invite page has
        // no field to attach an error to. Encoded compactly, like every closure above: Laravel's
        // own handler pretty-prints, so a second 404 body arriving from there would differ from
        // this one in whitespace as well as in text.
        $exceptions->render(fn (InviteNotUsable $e) => new JsonResponse(
            ['message' => 'This invite link is no longer valid. Ask whoever invited you for a new one.'],
            404,
        ));

        // 409, not 403: the refusal is about the Plan's STATE, not about who is asking - the
        // owner of a private Plan is refused exactly as an admin is. Its own message rather than
        // PlanNotEditable's, because "archived" and "private" are different facts and a client
        // that cannot tell them apart cannot say anything useful. No remedy in the sentence,
        // because `visibility` is not writable anywhere in Cycle 1. Encoded compactly, like
        // every closure above.
        $exceptions->render(fn (PlanNotInvitable $e) => new JsonResponse(
            ['message' => 'This Plan is private, so nobody else can be invited to it.'],
            409,
        ));

        // 409, like PlanNotInvitable and PlanNotEditable above - the request is well-formed and
        // the caller did nothing wrong, so this is a state conflict rather than a validation
        // failure. UNLIKE every exception above, this class carries NO dontReport() entry: a
        // non-member probing a Plan id or a dead invite link is expected traffic at a rate that
        // scales with traffic, but a plan_invites row carrying role = 'owner' is a data-integrity
        // signal - see OwnerInviteNotAcceptable's own docblock for the human ruling behind this.
        // Leaving it reportable is what makes the accompanying Log::warning() in AcceptInvite
        // mean something: this is the one refusal in the wave meant to be noticed, not absorbed.
        $exceptions->render(fn (OwnerInviteNotAcceptable $e) => new JsonResponse(
            ['message' => 'This invite cannot be accepted because it would make you a second owner of this Plan.'],
            409,
        ));

        // One body for a malformed {invite}, an unknown one, and one that belongs to a
        // different Plan - see PlanInviteNotFound. A caller who can see this Plan must not be
        // able to tell "that invite exists, but not here" from "that invite does not exist",
        // the same reasoning PlanMemberNotFound's closure above states for {user}. Encoded
        // compactly, like every closure above it: Laravel's own handler pretty-prints, so a
        // second 404 body arriving from there would differ from this one in whitespace as well
        // as in text.
        $exceptions->render(fn (PlanInviteNotFound $e) => new JsonResponse(
            ['message' => 'That invite is no longer available.'],
            404,
        ));

        // One body for a malformed {message}, an unknown message id, and a message id that
        // belongs to a different Plan - see PlanMessageNotFound. Encoded compactly, like every
        // closure above it, for the same reason: Laravel's own handler pretty-prints.
        $exceptions->render(fn (PlanMessageNotFound $e) => new JsonResponse(
            ['message' => 'That message is no longer available.'],
            404,
        ));

        // One body for a malformed {suggestion}, an unknown one, one of another Plan and one from
        // a search a newer search has replaced - see AvailabilitySuggestionNotFound. Compact,
        // like every closure above.
        $exceptions->render(fn (AvailabilitySuggestionNotFound $e) => new JsonResponse(
            ['message' => 'That suggestion is no longer available.'],
            404,
        ));

        // 403 with its own body, not Laravel's generic one: NotMessageAuthor is an
        // authorship check, not a role check, so AuthorizationException's pretty-printed
        // "This action is unauthorized." would be indistinguishable from a role refusal the
        // role matrix already owns. Left reportable - see NotMessageAuthor's own docblock.
        // OAuth sign-in (ADR 0008). Every body carries a machine-readable `code` beside the
        // message, so a client can choose its own words without matching on prose. One body for
        // every refused token - which check failed is logged, never returned (see
        // InvalidIdToken). Encoded compactly, like every closure above.
        $exceptions->render(fn (InvalidIdToken $e) => new JsonResponse(
            ['message' => 'The sign-in could not be verified. Please try again.', 'code' => 'oauth_token_invalid'],
            401,
        ));

        // 409: the request is well formed and the token genuine, but linking would break ADR
        // 0008's strict rule. The message names the way forward without confirming more than
        // the provider's own token already told the caller.
        $exceptions->render(fn (OAuthEmailNotVerified $e) => new JsonResponse(
            ['message' => 'An account already uses this email address. Sign in with your password, then link this provider from your settings.', 'code' => 'oauth_email_unverified'],
            409,
        ));

        $exceptions->render(fn (OAuthAccountUnavailable $e) => new JsonResponse(
            ['message' => 'This email address belongs to an account that cannot be signed in to right now.', 'code' => 'oauth_account_unavailable'],
            409,
        ));

        $exceptions->render(fn (OAuthEmailMissing $e) => new JsonResponse(
            ['message' => 'The provider did not share an email address, so no account could be found or created.', 'code' => 'oauth_email_missing'],
            422,
        ));

        // 503 and reportable on purpose (no dontReport entry): a provider that is unconfigured
        // or whose keys cannot be fetched is an operational problem someone should see.
        $exceptions->render(fn (OAuthProviderUnavailable $e) => new JsonResponse(
            ['message' => 'This sign-in option is not available right now.', 'code' => 'oauth_provider_unavailable'],
            503,
        ));

        $exceptions->render(fn (LastSignInMethod $e) => new JsonResponse(
            ['message' => 'This is the only way to sign in to your account. Set a password or link another account first.', 'code' => 'oauth_last_sign_in_method'],
            409,
        ));

        $exceptions->render(fn (UnknownOAuthProvider $e) => new JsonResponse(
            ['message' => 'This sign-in provider is not supported.'],
            404,
        ));

        $exceptions->render(fn (OAuthIdentityNotLinked $e) => new JsonResponse(
            ['message' => 'That account is not linked.'],
            404,
        ));

        $exceptions->render(fn (NotMessageAuthor $e) => new JsonResponse(
            ['message' => 'You can only edit or delete your own messages.'],
            403,
        ));

        // One body for a malformed {group}, an unknown one, and one owned by someone else - see
        // GroupNotFound. Encoded compactly like every closure above.
        $exceptions->render(fn (GroupNotFound $e) => new JsonResponse(
            ['message' => 'Group not found.'],
            404,
        ));

        $exceptions->render(fn (GroupMemberNotFound $e) => new JsonResponse(
            ['message' => 'That person is not in this group.'],
            404,
        ));

        $exceptions->render(fn (GroupLimitReached $e) => new JsonResponse(
            ['message' => 'You already have the maximum number of groups. Delete one to create another.'],
            409,
        ));

        // One body for every invitation that cannot be answered - see InvitationNotFound.
        $exceptions->render(fn (InvitationNotFound $e) => new JsonResponse(
            ['message' => 'That invitation is no longer available.'],
            404,
        ));
    })->create();
