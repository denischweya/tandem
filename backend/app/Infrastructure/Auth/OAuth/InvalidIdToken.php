<?php

declare(strict_types=1);

namespace App\Infrastructure\Auth\OAuth;

use RuntimeException;

/**
 * One exception for every reason an ID token is refused - malformed, wrong algorithm, unknown
 * key, bad signature, wrong issuer or audience, expired, issued in the future, nonce mismatch.
 *
 * The reason is in the message for the log line and never reaches the response: telling a
 * caller which check failed helps someone crafting tokens and nobody else. The message never
 * contains the token itself (blueprint §88: never include tokens in exceptions).
 */
final class InvalidIdToken extends RuntimeException {}
