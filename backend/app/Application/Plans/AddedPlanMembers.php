<?php

declare(strict_types=1);

namespace App\Application\Plans;

/**
 * The outcome of POST /plans/{plan}/members.
 *
 * $invited are the people who now have a pending invitation they must accept. $unchanged are
 * the requested ids that needed nothing: already an active member, already invited, or - for a
 * Group's members only - no longer one of the actor's People. Every id in either list is one
 * the actor named directly or owns through their Group, so neither list tells them anything
 * about a stranger.
 */
final readonly class AddedPlanMembers
{
    /**
     * @param  list<AddedPlanMember>  $invited
     * @param  list<string>  $unchanged
     */
    public function __construct(
        public array $invited,
        public array $unchanged,
    ) {}
}
