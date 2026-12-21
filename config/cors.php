<?php

$origines = env('CORS_ALLOWED_ORIGINS', implode(',', [
    'https://stareheholding.com',
    'https://www.stareheholding.com',
    'https://api.stareheholding.com',
    'https://pos-beta.stareheholding.com',
    'https://www.pos-beta.stareheholding.com',
    'https://shop.stareheholding.com',
    'https://apipos-beta.stareheholding.com',
]));

$locales = env('APP_ENV') === 'local'
    ? ['http://localhost:5173', 'http://127.0.0.1:5173', 'http://localhost:3000']
    : [];

return [
    'paths' => [
        'api/*', 'auth/*', 'login', 'logout', 'register', 'sanctum/csrf-cookie',
        'broadcasting/auth', 'request-email-code', 'verify-email-code', 'enable-email-2fa',
        'disable-email-2fa', '2fa-email-status', 'fournisseurs/*', 'rfq/*', 'devis/*',
        'commandes-fournisseurs/*', 'receptions-fournisseurs/*', 'paiements-fournisseurs/*',
    ],
    'allowed_methods' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'],
    'allowed_origins' => array_merge(array_filter(explode(',', $origines)), $locales),
    'allowed_origins_patterns' => [],
    'allowed_headers' => [
        'Accept', 'Authorization', 'Content-Type', 'Origin', 'X-Requested-With',
        'X-CSRF-TOKEN', 'X-XSRF-TOKEN', 'X-Socket-ID', 'X-API-KEY',
        'X-Inertia', 'X-Inertia-Version',
    ],
    'exposed_headers' => ['Content-Disposition'],
    'max_age' => 86400,
    'supports_credentials' => true,
];
