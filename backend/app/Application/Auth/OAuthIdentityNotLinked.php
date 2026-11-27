<?php

declare(strict_types=1);

namespace App\Application\Auth;

use RuntimeException;

/** DELETE /me/identities/{provider} for a provider the caller has not linked. 404. */
final class OAuthIdentityNotLinked extends RuntimeException {}
