<?php

declare(strict_types=1);

namespace App\Application\Groups;

use RuntimeException;

/**
 * DELETE /groups/{group}/members/{user} naming someone who is not in the Group. Only reachable
 * after the owner check has passed, so it discloses nothing beyond the owner's own Group.
 */
final class GroupMemberNotFound extends RuntimeException {}
