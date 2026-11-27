<?php

declare(strict_types=1);

namespace App\Application\Scheduling;

use App\Application\Plans\PlanNotVisible;
use App\Application\Plans\PlanRepository;
use App\Models\User;

/**
 * GET /plans/{plan}/suggestions: the latest search's suggestions, best first, for any active
 * member. An empty list when no search has run yet. Readable on an archived Plan too.
 */
final readonly class ListPlanSuggestions
{
    public function __construct(private PlanRepository $plans, private SchedulingRepository $scheduling) {}

    /**
     * @return list<SuggestionView>
     *
     * @throws PlanNotVisible
     */
    public function execute(User $actor, string $planId): array
    {
        $this->plans->findVisibleTo($planId, $actor->id);

        return $this->scheduling->latestSearch($planId, $actor->id)->suggestions ?? [];
    }
}
