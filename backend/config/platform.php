<?php

return [
    // Subdomains of this domain are trusted; any other tenant domain must pass DNS verification.
    'base_domain' => env('PLATFORM_BASE_DOMAIN', 'localhost'),

    // Used to build links that open the React app on a tenant's domain.
    'frontend_scheme' => env('FRONTEND_SCHEME', 'http'),
    'frontend_port' => env('FRONTEND_PORT'),

    'activation_hours' => 72,
];
