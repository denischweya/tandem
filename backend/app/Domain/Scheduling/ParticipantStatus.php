<?php

declare(strict_types=1);

namespace App\Domain\Scheduling;

/**
 * A member's standing on a confirmed event, seeded from their answer to the suggestion the
 * event was confirmed from. A member who never answered is Pending, not Accepted.
 */
enum ParticipantStatus: string
{
    case Accepted = 'accepted';
    case Tentative = 'tentative';
    case Declined = 'declined';
    case Pending = 'pending';

    public static function fromResponse(?SuggestionResponse $response): self
    {
        return match ($response) {
            SuggestionResponse::Available => self::Accepted,
            SuggestionResponse::Maybe => self::Tentative,
            SuggestionResponse::Unavailable => self::Declined,
            null => self::Pending,
        };
    }
}
