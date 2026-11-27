<?php

declare(strict_types=1);

namespace App\Infrastructure\Auth\OAuth;

use RuntimeException;

/**
 * The provider cannot be used right now: it has no client IDs configured in this environment,
 * or its signing keys could not be fetched. Neither is the caller's fault, so this is a 503,
 * not a 401 - a client should offer another way in rather than tell the user they did
 * something wrong.
 */
final class OAuthProviderUnavailable extends RuntimeException {}
