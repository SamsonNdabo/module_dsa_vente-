<?php

return [
    'docs_ips' => array_filter(explode(',', (string) env('DOCS_ALLOWED_IPS', ''))),
    'reset_url' => env('PASSWORD_RESET_URL', 'https://pos-beta.stareheholding.com/reset-password'),
    'enforce_password_expiry' => (bool) env('ENFORCE_PASSWORD_EXPIRY', false),
];
