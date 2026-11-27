<?php

declare(strict_types=1);

namespace App\Application\Auth;

use RuntimeException;

/** POST /auth/oauth/{provider} with a provider that is not apple or google. 404. */
final class UnknownOAuthProvider extends RuntimeException {}
