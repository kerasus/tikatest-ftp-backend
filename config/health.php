<?php

return [
    /*
    |--------------------------------------------------------------------------
    | SSL Check Domain
    |--------------------------------------------------------------------------
    |
    | Domain or hostname used for SSL certificate expiration checks.
    | Falls back to APP_URL host when DOMAIN is not explicitly set.
    |
    */
    'ssl_domain' => env('DOMAIN') ?: parse_url((string) env('APP_URL', ''), PHP_URL_HOST),
];
