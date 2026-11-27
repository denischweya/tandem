<?php

declare(strict_types=1);

namespace App\Application\Auth;

use App\Domain\Users\Email;
use App\Infrastructure\Auth\DummyPasswordHash;
use App\Infrastructure\Auth\LoginRateLimiter;
use App\Models\User;
use Illuminate\Support\Facades\Hash;

final readonly class Login
{
    public function __construct(
        private IssueSession $issueSession,
        private LoginRateLimiter $rateLimiter,
        private DummyPasswordHash $dummyPasswordHash,
    ) {}

    /**
     * $ip identifies the caller for the per-IP half of spec §8.2's login throttle; it is a
     * plain string, not a Request, so this use case stays free of the HTTP layer.
     */
    public function execute(Email $email, string $password, ?DeviceDescriptor $descriptor, string $ip): Session
    {
        $emailString = $email->toString();

        // Checked before the attempt, against attempts already on record - not this
        // request's own outcome, which is not yet known. This is the reason the throttle
        // cannot live in route middleware any more: middleware decides before the
        // controller runs, and spec §8.2 now counts failures, not requests.
        $this->rateLimiter->ensureNotExceeded($ip, $emailString);

        try {
            $session = $this->attempt($emailString, $password, $descriptor);
        } catch (InvalidCredentials $e) {
            $this->rateLimiter->hit($ip, $emailString);

            throw $e;
        }

        // A successful sign-in is evidence the (ip, email) pair was legitimate, so it must
        // not spend any of the budget a later legitimate attempt will need - that is the
        // whole point of counting failures instead of requests.
        $this->rateLimiter->clear($ip, $emailString);

        return $session;
    }

    private function attempt(string $email, string $password, ?DeviceDescriptor $descriptor): Session
    {
        $user = User::query()->where('email', $email)->first();

        if ($user === null) {
            // Constant-time half of the sign-in-failure oracle: this keeps the unknown-email
            // path costing the same as the wrong-password path. The identical-response test
            // covers the other half, the body.
            Hash::check($password, $this->dummyPasswordHash->value());

            throw new InvalidCredentials;
        }

        if (! Hash::check($password, $user->password_hash)) {
            throw new InvalidCredentials;
        }

        if ($user->suspended_at !== null) {
            throw new InvalidCredentials;
        }

        return $this->issueSession->execute($user, $descriptor);
    }
}
