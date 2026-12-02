<?php

declare(strict_types=1);

namespace App\Infrastructure\Notifications\Sms;

use App\Domain\Shared\PhoneNumber;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Support\Facades\RateLimiter;

/**
 * What stops POST /plans/{plan}/invites/sms being a way to text strangers at Tandem's expense.
 * The route's own throttle:plan-invites counts REQUESTS; a request can carry several numbers
 * and each one costs money and lands on somebody's phone, so these four limits count MESSAGES,
 * from inside the use case, the way LoginRateLimiter counts failures rather than requests.
 *
 *   - 30 a day per sender, and 60 a day per Plan (a Plan can have several organisers).
 *   - 1 a day per number per Plan: a second invite to the same Plan is a nag, not an invite.
 *   - 3 a day per number across the whole API, whoever is sending: nobody's phone becomes the
 *     target of a pile-on, and a number harvested by many accounts stops being reachable.
 *
 * A number is only ever part of a cache key as its SHA-256, so the cache holds no phone
 * numbers. Only accepted messages are counted: a gateway failure spends nothing.
 */
final readonly class SmsInviteRateLimiter
{
    public const PER_SENDER_PER_DAY = 30;

    public const PER_PLAN_PER_DAY = 60;

    public const PER_NUMBER_PER_PLAN_PER_DAY = 1;

    public const PER_NUMBER_PER_DAY = 3;

    private const DECAY_SECONDS = 24 * 60 * 60;

    /**
     * All or nothing: a request for more messages than the sender or the Plan has left is
     * refused whole, before anything is minted or sent, with the 429 the throttle middleware
     * would have produced.
     *
     * @throws ThrottleRequestsException
     */
    public function ensureBudgetFor(string $senderId, string $planId, int $messages): void
    {
        foreach ([
            [$this->senderKey($senderId), self::PER_SENDER_PER_DAY],
            [$this->planKey($planId), self::PER_PLAN_PER_DAY],
        ] as [$key, $max]) {
            if (RateLimiter::remaining($key, $max) < $messages) {
                throw new ThrottleRequestsException('Too Many Attempts.', null, [
                    'Retry-After' => max(1, RateLimiter::availableIn($key)),
                ]);
            }
        }
    }

    public function alreadyTextedForPlan(PhoneNumber $number, string $planId): bool
    {
        return RateLimiter::tooManyAttempts($this->numberPlanKey($number, $planId), self::PER_NUMBER_PER_PLAN_PER_DAY);
    }

    public function numberIsSaturated(PhoneNumber $number): bool
    {
        return RateLimiter::tooManyAttempts($this->numberKey($number), self::PER_NUMBER_PER_DAY);
    }

    public function recordSent(string $senderId, string $planId, PhoneNumber $number): void
    {
        RateLimiter::hit($this->senderKey($senderId), self::DECAY_SECONDS);
        RateLimiter::hit($this->planKey($planId), self::DECAY_SECONDS);
        RateLimiter::hit($this->numberPlanKey($number, $planId), self::DECAY_SECONDS);
        RateLimiter::hit($this->numberKey($number), self::DECAY_SECONDS);
    }

    private function senderKey(string $senderId): string
    {
        return 'sms-invites:sender:'.$senderId;
    }

    private function planKey(string $planId): string
    {
        return 'sms-invites:plan:'.$planId;
    }

    private function numberPlanKey(PhoneNumber $number, string $planId): string
    {
        return 'sms-invites:number-plan:'.hash('sha256', $number->toString().'|'.$planId);
    }

    private function numberKey(PhoneNumber $number): string
    {
        return 'sms-invites:number:'.hash('sha256', $number->toString());
    }
}
