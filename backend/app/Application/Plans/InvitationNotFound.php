<?php

declare(strict_types=1);

namespace App\Application\Plans;

use RuntimeException;

/**
 * One 404 for accepting or declining an invitation that is not there: a malformed or unknown
 * {plan}, a Plan the actor was never added to, one they already accepted, declined, left or were
 * removed from, and - for accept - a Plan that has since been archived. Indistinguishable on
 * purpose, for InviteNotUsable's reason: the route is reachable by people who are not members,
 * so it must not tell them anything about a Plan beyond "there is nothing to answer here".
 */
final class InvitationNotFound extends RuntimeException {}
