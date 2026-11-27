<?php

declare(strict_types=1);

namespace App\Application\Plans;

use DateTimeImmutable;

/**
 * One pending invitation in GET /invitations: a Plan an owner or admin added the viewer to
 * through POST /plans/{plan}/members, which the viewer has not accepted or declined yet.
 *
 * Exactly what InvitePreview shows a link holder - title, the owner's display name and the
 * active member count - plus when they were asked. Not the description, the members or anything
 * else a member sees: an invitation is a question, and the answer to it is what grants access.
 */
final readonly class PlanInvitationView
{
    public function __construct(
        public string $planId,
        public string $planTitle,
        public string $ownerDisplayName,
        public int $memberCount,
        public DateTimeImmutable $invitedAt,
    ) {}
}
