<?php

declare(strict_types=1);

namespace App\Application\Users;

use RuntimeException;

/**
 * POST /me/password was called for an account that already has a password. 409 with code
 * password_already_set: that endpoint sets the FIRST password and asks for no proof beyond
 * the session, so it must never replace one - changing a password goes through
 * forgot-password, which proves control of the address.
 */
final class PasswordAlreadySet extends RuntimeException {}
