<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Makes every api/* request ask for JSON, whatever its Accept header said.
 *
 * bootstrap/app.php's shouldRenderJsonWhen() already makes the exception HANDLER answer JSON
 * for api/*, but two framework middlewares decide before the handler ever sees anything, from
 * $request->expectsJson() alone:
 *
 *   - Authenticate::unauthenticated() computes its redirect target eagerly for a non-JSON
 *     request, and the framework's default guest redirect is route('login'). This API has no
 *     `login` route, so a bare `curl` (or a monitor, or a browser) hitting an auth:sanctum
 *     route got RouteNotFoundException - a 500 - instead of a 401.
 *   - EnsureEmailIsVerified redirects a non-JSON request to route('verification.notice'),
 *     which does not exist either: the same 500, for an unverified user on a `verified` route.
 *
 * Forcing the header here fixes the cause rather than each symptom: every expectsJson() check
 * anywhere downstream now agrees with the handler. GLOBAL middleware rather than a member of
 * the 'api' group, so it runs before routing and also covers requests that never match a
 * route (404, 405) - and so the 'api' group stays exactly [SubstituteBindings], which
 * tests/Feature/RateLimit/LimiterRegistryTest.php asserts.
 *
 * Scoped to api/* only: /health and /ready at the root already answer JSON unconditionally,
 * and nothing else is served here.
 */
final class ForceJsonResponses
{
    /** @param  Closure(Request): Response  $next */
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->is('api', 'api/*')) {
            $request->headers->set('Accept', 'application/json');
        }

        return $next($request);
    }
}
