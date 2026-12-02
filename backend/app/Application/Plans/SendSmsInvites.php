<?php

declare(strict_types=1);

namespace App\Application\Plans;

use App\Application\Notifications\SmsSender;
use App\Domain\Plans\InviteChannel;
use App\Domain\Plans\MemberRole;
use App\Domain\Shared\PhoneNumber;
use App\Infrastructure\Notifications\Sms\SmsInviteRateLimiter;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Texts a Plan's invite link to people who are not on Tandem yet - the organiser picked them
 * from their phone's contacts.
 *
 * It adds no second invite system. Each number gets an ordinary single-use, member-role,
 * link-only invite from InvitePlanMember - so every refusal that guards POST /plans/{plan}/invites
 * (not a member: 404; not an organiser: 403; archived or private: 409) guards this too, the
 * invite shows up in GET /plans/{plan}/invites where it can be revoked, and it expires like
 * any other. The only new thing is the text message that carries the link.
 *
 * NO PHONE NUMBER IS STORED. Not on the invite row, not in the activity feed, not in the
 * outbox: the number exists for the length of the request, plus a SHA-256 of it in the rate
 * limiter's cache for a day. That is why this sends inside the request rather than through
 * the outbox the way an emailed invite does - the outbox is never pruned, and a number
 * written there would be kept for ever about someone who never agreed to anything.
 */
final readonly class SendSmsInvites
{
    /** The longest inviter name and Plan title a text will quote; both are user-written. */
    private const NAME_LIMIT = 30;

    private const TITLE_LIMIT = 40;

    public function __construct(
        private PlanRepository $plans,
        private InvitePlanMember $invitePlanMember,
        private SmsSender $sms,
        private SmsInviteRateLimiter $limiter,
    ) {}

    /**
     * @param  list<PhoneNumber>  $numbers  distinct
     *
     * @throws PlanNotVisible
     */
    public function execute(User $actor, string $planId, array $numbers): SmsInviteResults
    {
        // First, for InvitePlanMember's reason: a non-member gets the one 404 before anything
        // else can answer, the limiter included.
        $context = $this->plans->findVisibleTo($planId, $actor->id);

        $this->limiter->ensureBudgetFor($actor->id, $context->plan->id, count($numbers));

        $results = [];

        foreach ($numbers as $number) {
            $results[] = new SmsInviteResult(
                $number->toString(),
                $this->invite($actor, $context, $number),
            );
        }

        return new SmsInviteResults($results);
    }

    private function invite(User $actor, PlanContext $context, PhoneNumber $number): SmsInviteOutcome
    {
        if ($this->limiter->alreadyTextedForPlan($number, $context->plan->id)) {
            return SmsInviteOutcome::AlreadyInvited;
        }

        if ($this->limiter->numberIsSaturated($number)) {
            return SmsInviteOutcome::Failed;
        }

        // One transaction around the mint AND the send, so an invite exists only if its text
        // was accepted: a gateway refusal rolls the invite row and its activity row back,
        // leaving no live link that nobody was ever given. InvitePlanMember's own transaction
        // nests inside this one as a savepoint. The authorisation refusals it throws (403, 409)
        // end the whole request - they are the same for every number, and the first number
        // meets them before anything is sent.
        DB::beginTransaction();

        try {
            $issued = $this->invitePlanMember->execute(
                $actor,
                $context->plan->id,
                null,
                MemberRole::Member,
                InviteChannel::Sms,
            );

            $accepted = $this->sms->send($number, self::message(
                $issued->invitedByName ?? 'Someone',
                $context->plan->title,
                $issued->token,
            ));
        } catch (Throwable $exception) {
            DB::rollBack();

            throw $exception;
        }

        if (! $accepted) {
            DB::rollBack();

            return SmsInviteOutcome::Failed;
        }

        DB::commit();

        $this->limiter->recordSent($actor->id, $context->plan->id, $number);

        return SmsInviteOutcome::Sent;
    }

    /**
     * The link is blueprint §132's https://app.example.com/invite/{token}, built exactly as the
     * plan.invited mail handler builds it. The name and the title are the inviter's own words,
     * so they are flattened to one line and cut short: a text is no place for a paragraph, and
     * a long title must not be able to push the link out of the first screen.
     */
    public static function message(string $inviterName, string $planTitle, string $token): string
    {
        $url = rtrim((string) config('app.web_url'), '/').'/invite/'.$token;

        return sprintf(
            '%s invited you to "%s" on Tandem. Join here: %s',
            self::oneLine($inviterName, self::NAME_LIMIT),
            self::oneLine($planTitle, self::TITLE_LIMIT),
            $url,
        );
    }

    private static function oneLine(string $text, int $limit): string
    {
        return Str::limit(Str::squish($text), $limit, '…');
    }
}
