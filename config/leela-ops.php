<?php

return [
    // The Omnea single sign-on server (omnea-api). Ops signs people in through it with OAuth2 authorization code + PKCE.
    'sso' => [
        'issuer' => env('OPS_SSO_ISSUER', 'https://user.omnea.in'),
        'client_id' => env('OPS_SSO_CLIENT_ID'),
        // Only for a confidential client (registered without --public). PKCE is used either way.
        'client_secret' => env('OPS_SSO_CLIENT_SECRET'),
        'redirect_uri' => env('OPS_SSO_REDIRECT_URI', 'https://ops.leelashop.in/ops/auth/callback'),
        'scope' => env('OPS_SSO_SCOPE', ''),
        'userinfo_path' => env('OPS_SSO_USERINFO_PATH', '/api/auth/userinfo'),
        // How long a userinfo answer (roles and permissions) may be reused. A revoked role takes at most this long to bite.
        'userinfo_cache_seconds' => (int) env('OPS_SSO_USERINFO_CACHE', 60),
    ],

    'routes' => [
        'enabled' => (bool) env('OPS_ROUTES', true),
        'prefix' => 'ops',
        'middleware' => ['web'],
        // Where the browser lands after sign-in (the cost sheet page of the console).
        'landing' => env('OPS_LANDING', '/costs'),
    ],

    // The public blessings endpoints behind leelashop.in/bless (see docs/blessings.md). Off until a host is ready for them.
    'blessings' => [
        'enabled' => (bool) env('LEELA_BLESSINGS', false),
        'prefix' => 'api/blessings',
        'middleware' => ['api'],
    ],

    // Costing settings until the settings table is ported (see docs/phase-3b-costing-engine.md).
    'costing' => [],
];
