<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'brevo' => [
        'key' => env('BREVO_API_KEY'),
    ],

    /*
    |--------------------------------------------------------------------------
    | SMS (plan invites by text message)
    |--------------------------------------------------------------------------
    |
    | `sms.driver` is `twilio` or `log`. Left unset it is `twilio` when the Twilio
    | credentials below are complete and `log` otherwise, so an environment with
    | no SMS account writes each message to the log instead of sending it.
    |
    | Twilio needs the account SID and auth token, plus a sender: a Messaging
    | Service SID (preferred) or a From number / alphanumeric sender id.
    |
    */

    'sms' => [
        'driver' => env('SMS_DRIVER'),
    ],

    'twilio' => [
        'account_sid' => env('TWILIO_ACCOUNT_SID'),
        'auth_token' => env('TWILIO_AUTH_TOKEN'),
        'from' => env('TWILIO_FROM'),
        'messaging_service_sid' => env('TWILIO_MESSAGING_SERVICE_SID'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Sign in with Google / Apple (ADR 0008)
    |--------------------------------------------------------------------------
    |
    | `client_ids` is every OAuth client whose ID tokens this API accepts as the
    | `aud` claim. An empty list disables the provider: POST /auth/oauth/{provider}
    | then answers 503, and clients hide the button when their own ID is missing.
    |
    | Google: the iOS client ID, the Android client ID and the web client ID. A
    | native Android sign-in mints tokens whose `aud` is the WEB client ID, so the
    | web ID is needed even with no web sign-in.
    |
    | Apple: the app's bundle ID (native sign-in) and, for web sign-in, the
    | Services ID. Apple tokens carry the SHA-256 of the client's nonce.
    |
    */

    'oauth' => [
        'google' => [
            'client_ids' => array_values(array_filter([
                env('GOOGLE_OAUTH_IOS_CLIENT_ID'),
                env('GOOGLE_OAUTH_ANDROID_CLIENT_ID'),
                env('GOOGLE_OAUTH_WEB_CLIENT_ID'),
            ])),
            'issuers' => ['https://accounts.google.com', 'accounts.google.com'],
            'jwks_uri' => env('GOOGLE_OAUTH_JWKS_URI', 'https://www.googleapis.com/oauth2/v3/certs'),
            'nonce_required' => false,
            'nonce_hashed' => false,
        ],

        'apple' => [
            'client_ids' => array_values(array_filter([
                env('APPLE_OAUTH_BUNDLE_ID'),
                env('APPLE_OAUTH_SERVICES_ID'),
            ])),
            'issuers' => ['https://appleid.apple.com'],
            'jwks_uri' => env('APPLE_OAUTH_JWKS_URI', 'https://appleid.apple.com/auth/keys'),
            'nonce_required' => true,
            'nonce_hashed' => true,

            // Token revocation (App Store Review Guideline 5.1.1(v)). With all four set, the
            // app's one-time authorization code is exchanged for a refresh token at sign-in,
            // and that token is revoked when the account is deleted or Apple is unlinked.
            // Any one missing and both steps are skipped: sign-in works exactly as before.
            // The key is a Sign in with Apple key (.p8) from Certificates, Identifiers &
            // Profiles -> Keys; APPLE_PRIVATE_KEY takes its contents (newlines may be written
            // as \n) or a path to the file.
            'team_id' => env('APPLE_TEAM_ID'),
            'key_id' => env('APPLE_KEY_ID'),
            'private_key' => env('APPLE_PRIVATE_KEY'),
            'bundle_id' => env('APPLE_OAUTH_BUNDLE_ID'),
            'token_uri' => env('APPLE_OAUTH_TOKEN_URI', 'https://appleid.apple.com/auth/token'),
            'revoke_uri' => env('APPLE_OAUTH_REVOKE_URI', 'https://appleid.apple.com/auth/revoke'),
        ],
    ],

];
