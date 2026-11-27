<?php

declare(strict_types=1);

namespace App\Application\Groups;

use RuntimeException;

/** POST /groups by an owner who already has GroupLimits::MAX_GROUPS_PER_OWNER Groups - a 409. */
final class GroupLimitReached extends RuntimeException {}
