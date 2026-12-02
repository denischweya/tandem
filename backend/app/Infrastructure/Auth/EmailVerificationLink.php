<?php

declare(strict_types=1);

namespace App\Infrastructure\Auth;

use App\Domain\Shared\Clock;
use App\Models\User;
use Illuminate\Support\Facades\URL;

final readonly class EmailVerificationLink
{
    private const TTL_HOURS = 24;

    public function __construct(private Clock $clock) {}

    /**
     * Returns a link to the WEB app, carrying the query string of a signed API URL.
     *
     * The web page (and the mobile app, which that page hands the same query to through
     * tandem://verify-email) relays the query verbatim to POST /api/v1/auth/verify-email. The
     * hash is sha1 of the current email, which is what invalidates an old link after an email
     * change - the id alone would not.
     *
     * Signed RELATIVE (absolute: false), so the HMAC covers the path and query and NOT the
     * scheme or host. An absolute signature binds the link to whatever root this process
     * believes it has - APP_URL here, because mail is built by the outbox dispatcher on the
     * CLI - and is then checked against the root of the request that relays it. Those are
     * different by construction in production: the web app's server calls the API on a
     * private address (API_BASE_URL=http://127.0.0.1:<port>/api/v1), and the phone reaches it
     * through a TLS-terminating proxy. Every emailed link was refused with 403 for that
     * reason alone. Nothing is lost by dropping the host: the APP_KEY is the secret, and a
     * link for this path is only ever useful against this API.
     */
    public function for(User $user): string
    {
        $signed = URL::temporarySignedRoute(
            'auth.verify-email',
            $this->clock->now()->modify('+'.self::TTL_HOURS.' hours'),
            ['id' => $user->id, 'hash' => sha1($user->email)],
            absolute: false,
        );

        $query = (string) parse_url($signed, PHP_URL_QUERY);

        return rtrim((string) config('app.web_url'), '/').'/verify-email?'.$query;
    }
}
