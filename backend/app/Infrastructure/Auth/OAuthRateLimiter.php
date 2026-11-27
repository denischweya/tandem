<?php

declare(strict_types=1);

namespace App\Infrastructure\Auth;

use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Blueprint §92 rate-limits OAuth alongside login, and this counts the same thing login's
 * limiter counts - FAILED attempts, not requests - for the same reason (see LoginRateLimiter):
 * a user signing in on several devices, or a client retrying through a timeout, must not lock
 * themselves out with legitimate traffic.
 *
 * Per IP only. Login also keys on the email, but here the email is not known until the token
 * has been verified, and a refused token's claims are exactly the ones that cannot be trusted
 * to pick a bucket. A refusal of a VERIFIED token (an unverified-email collision, a deleted or
 * suspended account) counts too: each one is a probe of who has an account.
 */
final readonly class OAuthRateLimiter
{
    private const MAX_ATTEMPTS = 10;

    private const DECAY_SECONDS = 15 * 60;

    /** @throws ThrottleRequestsException */
    public function ensureNotExceeded(string $ip): void
    {
        $key = $this->key($ip);

        if (! RateLimiter::tooManyAttempts($key, self::MAX_ATTEMPTS)) {
            return;
        }

        throw new ThrottleRequestsException('Too Many Attempts.', null, [
            'Retry-After' => RateLimiter::availableIn($key),
        ]);
    }

    public function hit(string $ip): void
    {
        RateLimiter::hit($this->key($ip), self::DECAY_SECONDS);
    }

    private function key(string $ip): string
    {
        return 'auth-oauth:ip:'.$ip;
    }
}
