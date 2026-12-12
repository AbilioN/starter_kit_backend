<?php

/*
|--------------------------------------------------------------------------
| The platform: customer accounts, the directory, the portal
|--------------------------------------------------------------------------
|
| Root docs/29-customer-portal-and-platform.md. The platform is a separate
| service that owns a person's account; this CRM owns the relationship. The
| two trust each other through RS256 JWTs signed with their own keys and
| verified against each other's JWKS, so no secret is shared and nothing is
| called back to check a token.
|
*/

return [

    // Off: outbox rows are still written (in the same transaction as the
    // change they announce) and never sent, and the endpoints the platform
    // and the portal clients call answer 404 — an installation that has not
    // opted in looks like one where this was never built.
    'enabled' => (bool) env('PLATFORM_ENABLED', false),

    // Who signs what. Incoming tokens must be issued by `platform_issuer` for
    // `crm_issuer`; outgoing ones are issued by `crm_issuer` for the platform.
    'platform_issuer' => env('PLATFORM_ISSUER', 'platform'),
    'crm_issuer' => env('PLATFORM_CRM_ISSUER', 'crm'),

    'platform_jwks_url' => env('PLATFORM_JWKS_URL', 'http://platform-api:8010/.well-known/jwks.json'),
    'webhook_url' => env('PLATFORM_WEBHOOK_URL', 'http://platform-api:8010/v1/crm/webhooks'),

    // The CRM's own RSA-2048 private key (`php artisan platform:keys`).
    // Git-ignored with the rest of storage/app.
    'key_path' => env('PLATFORM_KEY_PATH', storage_path('app/keys/crm-platform.pem')),

    // The CRM's address as a browser or a phone reaches it, told to the
    // platform as a business's `crm_base_url`. `{tenant}` is replaced by the
    // tenant's subdomain, for production (`https://{tenant}.example.com`);
    // without it, the URL is used as-is and clients append ?tenant= (local).
    'public_base_url' => env('PLATFORM_PUBLIC_BASE_URL', env('APP_URL', 'http://localhost')),

    // The web portal, as the person opens it: the CRM's own e-mails link to
    // it (a proposal: `<url>/b/<tenant>/proposals/<id>`, root docs/32 §4.1).
    'portal_web_url' => env('PORTAL_WEB_URL', 'http://localhost:3005'),

    // The platform's JWKS is cached this long, and refetched once when a
    // token names a key id the cache does not hold (a rotation).
    'jwks_cache_seconds' => (int) env('PLATFORM_JWKS_CACHE_SECONDS', 600),

    // Clock skew tolerated on exp / nbf / iat.
    'leeway_seconds' => 30,

    // Lifetime of the server tokens this CRM signs (webhooks).
    'server_token_ttl_seconds' => 300,

    'http_timeout_seconds' => (int) env('PLATFORM_HTTP_TIMEOUT', 10),

    // Must stay listed in config/horizon.php, or deliveries never run (the
    // scheduled platform:deliver-outbox still would, a minute later).
    'queue' => 'platform',

    // How long an Idempotency-Key answer is kept.
    'idempotency_hours' => 24,
];
