<?php

declare(strict_types=1);

namespace App\Application\Scheduling;

use RuntimeException;

/**
 * One 404 for a malformed {suggestion}, an unknown one, one belonging to another Plan, and one
 * from a search that a newer search on the same Plan has since replaced - a client acting on a
 * stale suggestion list, which is expected control flow. Only ever thrown after findVisibleTo()
 * has proved the caller can see the Plan, so the precise sentence discloses nothing.
 */
final class AvailabilitySuggestionNotFound extends RuntimeException {}
