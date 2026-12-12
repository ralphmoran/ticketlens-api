<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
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

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'anthropic' => [
        'key' => env('ANTHROPIC_API_KEY'),
        'url' => 'https://api.anthropic.com/v1/messages',
        'version' => '2023-06-01',
        'model' => 'claude-haiku-4-5-20251001',
        'max_tokens' => 256,
    ],

    'groq' => [
        'key' => env('GROQ_API_KEY'),
        'url' => 'https://api.groq.com/openai/v1/chat/completions',
        // llama-3.3-70b-versatile was decommissioned by Groq 2026-08-16 (HTTP 404
        // on every call since) — openai/gpt-oss-120b is Groq's own recommended
        // replacement. See console.groq.com/docs/deprecations.
        'model' => 'openai/gpt-oss-120b',
        'max_tokens' => 256,
    ],

    'lemonsqueezy' => [
        'api_key' => env('LEMONSQUEEZY_API_KEY'),
        'validate_url' => env('LEMONSQUEEZY_VALIDATE_URL', 'https://api.lemonsqueezy.com/v1/licenses/validate'),
        'signing_secret' => env('LEMON_SQUEEZY_WEBHOOK_SECRET'),
    ],

    // Ed25519 key for offline-verifiable entitlement tokens. Private key: env only,
    // base64 of a 64-byte libsodium secret key. Unset disables signing (tokens omitted).
    'license_signing' => [
        'kid'        => env('LICENSE_SIGNING_KID'),
        'secret_key' => env('LICENSE_SIGNING_SECRET_KEY'),
    ],

    'slack' => [
        'client_id'      => env('SLACK_CLIENT_ID'),
        'client_secret'  => env('SLACK_CLIENT_SECRET'),
        'signing_secret' => env('SLACK_SIGNING_SECRET'),
        'redirect_uri'   => env('SLACK_REDIRECT_URI'),
    ],

];
