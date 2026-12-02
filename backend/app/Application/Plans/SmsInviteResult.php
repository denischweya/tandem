<?php

declare(strict_types=1);

namespace App\Application\Plans;

/** One requested number, as normalised E.164, and what became of its invite. */
final readonly class SmsInviteResult
{
    public function __construct(
        public string $phoneNumber,
        public SmsInviteOutcome $outcome,
    ) {}
}
