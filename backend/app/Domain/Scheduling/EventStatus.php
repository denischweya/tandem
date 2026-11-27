<?php

declare(strict_types=1);

namespace App\Domain\Scheduling;

enum EventStatus: string
{
    case Confirmed = 'confirmed';
    case Cancelled = 'cancelled';
}
