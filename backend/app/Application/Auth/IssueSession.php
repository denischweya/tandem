<?php

declare(strict_types=1);

namespace App\Application\Auth;

use App\Domain\Shared\Clock;
use App\Infrastructure\Auth\RefreshTokenIssuer;
use App\Infrastructure\Auth\TokenIssuer;
use App\Models\Device;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Mints the access/refresh token pair (ADR 0003) for a user who has already proved who they
 * are - by password in Login, by a verified ID token in OAuthSignIn. One implementation, so
 * the two ways in cannot drift apart in what a session is.
 */
final readonly class IssueSession
{
    public function __construct(
        private TokenIssuer $tokenIssuer,
        private RefreshTokenIssuer $refreshTokenIssuer,
        private Clock $clock,
    ) {}

    public function execute(User $user, ?DeviceDescriptor $descriptor): Session
    {
        return DB::transaction(function () use ($user, $descriptor): Session {
            $device = $descriptor === null ? null : $this->rememberDevice($user, $descriptor);

            $access = $this->tokenIssuer->issue($user);
            $refresh = $this->refreshTokenIssuer->issue($user, $device);

            return new Session(
                $access->plaintext,
                $access->expiresAt,
                $refresh->plaintext,
                // The model's cast gives a Carbon; the DTO's contract is DateTimeImmutable,
                // which Carbon satisfies through toDateTimeImmutable() without the DTO having
                // to know about Carbon at all.
                $refresh->model->expires_at->toDateTimeImmutable(),
                $user,
            );
        });
    }

    private function rememberDevice(User $user, DeviceDescriptor $descriptor): Device
    {
        // updateOrCreate, not create: UNIQUE(user_id, install_id) makes a second sign-in on
        // the same phone throw otherwise, and signing in twice on one device is the common
        // case rather than an edge case.
        return Device::query()->updateOrCreate(
            ['user_id' => $user->id, 'install_id' => $descriptor->installId],
            ['platform' => $descriptor->platform, 'last_seen_at' => $this->clock->now()],
        );
    }
}
