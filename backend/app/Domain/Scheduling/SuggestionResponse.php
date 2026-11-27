<?php

declare(strict_types=1);

namespace App\Domain\Scheduling;

/** A member's own answer to a suggested time (blueprint §23). */
enum SuggestionResponse: string
{
    case Available = 'available';
    case Maybe = 'maybe';
    case Unavailable = 'unavailable';
}
