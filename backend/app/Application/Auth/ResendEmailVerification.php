<?php

declare(strict_types=1);

namespace App\Application\Auth;

use App\Infrastructure\Outbox\OutboxWriter;
use App\Models\User;

final readonly class ResendEmailVerification
{
    public const EVENT_TYPE = 'user.verification_requested';

    public function __construct(private OutboxWriter $outbox) {}

    /**
     * Queues a fresh verification email for an unverified user, through the same outbox and
     * the same VerifyEmailMail the registration path uses. Returns whether anything was
     * queued.
     *
     * Idempotent on an already verified address: nothing is written and false is returned, so
     * the controller can answer 204 rather than 202. Not an error - a second device, or a
     * stale screen, asking after the address was confirmed elsewhere is expected control flow.
     *
     * A new link does NOT invalidate an earlier one. Verification links are stateless
     * temporary signed URLs (see EmailVerificationLink): nothing is stored per link, so every
     * link stays valid until its own 24-hour expiry, or until the email changes (the sha1 hash
     * in the payload). That is the existing token design, and it is harmless here - each link
     * can only ever verify the address it was sent to, which is exactly what it is for.
     *
     * No transaction: the outbox row is the only write, so there is nothing for it to commit
     * or roll back together with.
     */
    public function execute(User $user): bool
    {
        if ($user->email_verified_at !== null) {
            return false;
        }

        // The same payload shape as user.registered, so the dispatcher's handler for this type
        // is that handler - see AppServiceProvider.
        $this->outbox->write('User', $user->id, self::EVENT_TYPE, ['user_id' => $user->id]);

        return true;
    }
}
