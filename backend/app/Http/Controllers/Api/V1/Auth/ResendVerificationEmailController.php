<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Auth;

use App\Application\Auth\ResendEmailVerification;
use App\Http\Controllers\Concerns\RequiresAuthenticatedUser;
use Dedoc\Scramble\Attributes\Endpoint;
use Dedoc\Scramble\Attributes\Response as ResponseDoc;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Authenticated only. An unauthenticated by-email variant was considered and left out: the
 * clients only reach the verify-email screen holding the session that registration or login
 * issued, and a by-email endpoint would add a second account-existence surface to defend for
 * no user who needs it.
 *
 * 202 when a mail was queued (the outbox sends it after the response, so "accepted" is the
 * honest status), 204 when the address is already verified and nothing was sent. A client
 * treats both as success; 204 additionally tells it to refresh the user.
 */
final class ResendVerificationEmailController
{
    use RequiresAuthenticatedUser;

    #[Endpoint(
        title: 'Resend the email verification link',
        description: 'Queues a new verification email for the signed-in user and answers 202. If the address is already verified, nothing is sent and the answer is 204. Earlier links stay valid until they expire: a new link does not invalidate an old one. Limited to 1 request per minute and 6 per hour per user; a 429 carries Retry-After.',
    )]
    #[ResponseDoc(status: 429, description: 'Too many resend requests: 1 per minute and 6 per hour per user. Carries Retry-After.', type: 'array{message: string}')]
    public function __invoke(Request $request, ResendEmailVerification $resend): Response
    {
        $user = $this->requireAuthenticatedUser($request->user(), 'POST /auth/email/verification-notification');

        if ($resend->execute($user)) {
            return response()->noContent(202);
        }

        return response()->noContent();
    }
}
