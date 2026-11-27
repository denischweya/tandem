<?php

declare(strict_types=1);

namespace App\Application\Auth;

use RuntimeException;

/**
 * The provider's email belongs to an account that is deleted (inside its grace window) or suspended. 409 with code oauth_account_unavailable - deliberately the same body for both, so the endpoint does not say which.
 */
final class OAuthAccountUnavailable extends RuntimeException {}
