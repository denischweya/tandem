<?php

declare(strict_types=1);

namespace App\Application\Plans;

/** One person POST /plans/{plan}/members has just put into the `invited` state. */
final readonly class AddedPlanMember
{
    public function __construct(
        public string $userId,
        public string $displayName,
    ) {}
}
