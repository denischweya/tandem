<?php

declare(strict_types=1);

namespace App\Application\Plans;

final readonly class ListPlanInvitations
{
    public function __construct(private PlanInvitationRepository $members) {}

    /**
     * The viewer's own pending invitations, newest first. Only active Plans: an invitation to a
     * Plan archived since cannot be accepted, so listing it would offer a button that 404s.
     *
     * @return CursorPage<PlanInvitationView>
     */
    public function execute(string $userId, PageQuery $query): CursorPage
    {
        return $this->members->listInvitationsFor($userId, $query);
    }
}
