<?php

declare(strict_types=1);

namespace App\Application\Auth;

use RuntimeException;

/**
 * The provider gave no email and the identity is not linked yet, so there is no account to find and nothing to create one with. 422 with code oauth_email_missing.
 */
final class OAuthEmailMissing extends RuntimeException {}
