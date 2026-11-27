<?php

declare(strict_types=1);

namespace App\Application\Auth;

use RuntimeException;

/**
 * An unverified provider email matches an existing account (ADR 0008's strict linking rule). 409 with code oauth_email_unverified: the remedy is to sign in with the password and link from settings, or use a provider that verifies the address.
 */
final class OAuthEmailNotVerified extends RuntimeException {}
