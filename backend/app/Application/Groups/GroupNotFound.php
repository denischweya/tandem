<?php

declare(strict_types=1);

namespace App\Application\Groups;

use RuntimeException;

/**
 * One 404 for a malformed {group}, a non-canonical (uppercase) spelling, an unknown Group, and
 * a Group someone else owns - rendered {"message":"Group not found."} by bootstrap/app.php. A
 * 403 for the last case would confirm the Group exists, and a Group's existence (and, through
 * GET, its name) is private to its owner: PlanNotVisible's reasoning, applied to Groups.
 */
final class GroupNotFound extends RuntimeException {}
