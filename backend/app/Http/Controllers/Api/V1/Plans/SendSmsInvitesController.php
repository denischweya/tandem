<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Plans;

use App\Application\Plans\SendSmsInvites;
use App\Http\Controllers\Concerns\RequiresAuthenticatedUser;
use App\Http\Requests\Api\V1\Plans\SendSmsInvitesRequest;
use App\Http\Resources\Api\V1\Plans\SmsInvitesResource;
use Dedoc\Scramble\Attributes\Response;

final class SendSmsInvitesController
{
    use RequiresAuthenticatedUser;

    // 200, not 201: the response is a per-number report, and a request whose every text failed
    // still answers 200 with nothing created. {plan} is a raw string for
    // InvitePlanMemberController's reason.
    #[Response(status: 403, description: 'The signed-in member may not invite people to this Plan. Inviting requires Owner or Admin.', type: 'array{message: string}')]
    #[Response(status: 404, description: 'No Plan with this id is visible to the signed-in user. The same body is returned for a Plan that does not exist and for one the user is not an active member of.', type: 'array{message: string}')]
    #[Response(status: 409, description: 'The Plan cannot be invited to: it has been archived, or its visibility is private. The message distinguishes the two.', type: 'array{message: string}')]
    #[Response(status: 429, description: 'Too many invites. Requests share the invite budget (50 per day per user, 20 per hour per Plan); text messages are also capped at 30 per day per user and 60 per day per Plan, and a request for more than is left is refused whole. Carries Retry-After.', type: 'array{message: string}')]
    public function __invoke(SendSmsInvitesRequest $request, string $plan, SendSmsInvites $sendSmsInvites): SmsInvitesResource
    {
        $actor = $this->requireAuthenticatedUser($request->user(), 'POST /plans/{plan}/invites/sms');

        return SmsInvitesResource::make($sendSmsInvites->execute($actor, $plan, $request->phoneNumbers()));
    }
}
