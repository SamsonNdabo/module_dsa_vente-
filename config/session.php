<?php

return [
    'driver' => env('SESSION_DRIVER', 'database'),
    'lifetime' => (int) env('SESSION_LIFETIME', 60),
    'expire_on_close' => false,
    'encrypt' => true,
    'files' => storage_path('framework/sessions'),
    'connection' => env('SESSION_CONNECTION'),
    'table' => env('SESSION_TABLE', 'sessions'),
    'store' => env('SESSION_STORE'),
    'lottery' => [2, 100],

    // Identique sur le POS, l'API et le site principal.
    'cookie' => env('SESSION_COOKIE', 'pos_session'),
    'path' => '/',
    'domain' => env('SESSION_DOMAIN', '.stareheholding.com'),

    'secure' => env('SESSION_SECURE_COOKIE', true),
    'http_only' => true,
    // Les sous-domaines sont "same-site" : "lax" suffit.
    'same_site' => 'lax',
    'partitioned' => false,
];
