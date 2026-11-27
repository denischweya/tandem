<?php

declare(strict_types=1);

namespace App\Application\Auth;

use RuntimeException;

/**
 * Unlinking this identity would leave the account with no way to sign in: it is the only
 * linked provider and no password has been set. 409 with code oauth_last_sign_in_method - the
 * remedy is to set a password first (forgot-password works for any account) or link another
 * provider.
 */
final class LastSignInMethod extends RuntimeException {}
