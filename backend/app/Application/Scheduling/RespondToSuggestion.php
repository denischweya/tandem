<?php

declare(strict_types=1);

namespace App\Application\Scheduling;

use App\Application\Plans\PlanNotEditable;
use App\Application\Plans\PlanNotVisible;
use App\Application\Plans\PlanRepository;
use App\Domain\Plans\Capability;
use App\Domain\Plans\PlanPermissions;
use App\Domain\Plans\PlanStatus;
use App\Domain\Scheduling\SuggestionResponse;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * PUT /plans/{plan}/suggestions/{suggestion}/response: any active member says Available, Maybe
 * or Unavailable (blueprint §23). Idempotent - a second PUT overwrites the first. Only the
 * latest search's suggestions accept a response.
 */
final readonly class RespondToSuggestion
{
    public function __construct(private PlanRepository $plans, private SchedulingRepository $scheduling) {}

    /**
     * @throws PlanNotVisible
     * @throws AuthorizationException
     * @throws PlanNotEditable
     * @throws AvailabilitySuggestionNotFound
     */
    public function execute(User $actor, string $planId, string $suggestionId, SuggestionResponse $response): SuggestionView
    {
        $context = $this->plans->findVisibleTo($planId, $actor->id);

        if (! PlanPermissions::allows($context->role, Capability::SuggestTimes)) {
            throw new AuthorizationException;
        }

        if ($context->plan->status !== PlanStatus::Active->value) {
            throw new PlanNotEditable;
        }

        $suggestion = $this->scheduling->currentSuggestion($planId, $suggestionId)
            ?? throw new AvailabilitySuggestionNotFound;

        $this->scheduling->respond($suggestion->id, $actor->id, $response);

        return $this->scheduling->suggestionView($planId, $suggestion->id, $actor->id);
    }
}
