<?php

declare(strict_types=1);

namespace App\Infrastructure\Auth\OAuth;

use App\Models\OAuthIdentity;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Revokes a deleted or unlinked user's Apple authorization (App Store Review Guideline
 * 5.1.1(v)) off the request path. Dispatched after the deleting/unlinking transaction
 * commits, so account deletion never waits on, or fails because of, Apple.
 *
 * ShouldBeEncrypted: the payload carries the refresh token, and the queue store is not where
 * a credential should sit in plaintext. Retries with backoff on a transient failure; a final
 * failure is logged (`oauth.apple_revocation_failed`) for an operator to follow up - the
 * Tandem side of the deletion has already happened either way.
 */
final class RevokeAppleRefreshToken implements ShouldBeEncrypted, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 5;

    public function __construct(
        public readonly string $refreshToken,
        public readonly string $userId,
        public readonly string $reason,
    ) {
        $this->onQueue('low');
    }

    /**
     * Queues revocation of `$identity`'s stored Apple token, if it has one, to run after the
     * surrounding transaction commits. Never throws for the token itself: a value that no
     * longer decrypts (APP_KEY rotated without re-encrypting) is logged and skipped, because
     * the deletion or unlink it is part of must go ahead regardless.
     */
    public static function dispatchFor(OAuthIdentity $identity, string $reason): void
    {
        // rescue(): in practice a DecryptException from the `encrypted` cast, caught broadly so
        // no read failure of any kind can abort the deletion or unlink around it.
        $refreshToken = rescue(
            fn (): ?string => $identity->provider_refresh_token,
            function () use ($identity, $reason): false {
                Log::error('oauth.apple_revocation_failed', [
                    'event' => 'oauth.apple_revocation_failed',
                    'user_id' => $identity->user_id,
                    'reason' => $reason,
                    'error' => 'stored_token_undecryptable',
                ]);

                return false;
            },
            report: false,
        );

        if ($refreshToken === false) {
            return;
        }

        if ($refreshToken !== null) {
            self::dispatch($refreshToken, $identity->user_id, $reason)->afterCommit();
        }
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [60, 300, 900, 3600];
    }

    public function handle(AppleTokenClient $apple): void
    {
        if (! $apple->revoke($this->refreshToken)) {
            Log::warning('oauth.apple_revocation_skipped', [
                'event' => 'oauth.apple_revocation_skipped',
                'user_id' => $this->userId,
                'reason' => $this->reason,
                'why' => 'apple_credentials_not_configured',
            ]);

            return;
        }

        Log::info('oauth.apple_token_revoked', [
            'event' => 'oauth.apple_token_revoked',
            'user_id' => $this->userId,
            'reason' => $this->reason,
        ]);
    }

    public function failed(?Throwable $exception): void
    {
        Log::error('oauth.apple_revocation_failed', [
            'event' => 'oauth.apple_revocation_failed',
            'user_id' => $this->userId,
            'reason' => $this->reason,
            'error' => $exception?->getMessage(),
        ]);
    }
}
