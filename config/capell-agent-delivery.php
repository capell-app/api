<?php

declare(strict_types=1);

return [
    // The read-only addresses AI tools use stay off (404, not listed) until a site turns them on here or in the API settings.
    'enabled' => (bool) env('CAPELL_AGENT_DELIVERY_ENABLED', false),

    'middleware' => ['api'],
    'access_mode' => env('CAPELL_AGENT_DELIVERY_ACCESS_MODE', 'public'),

    // Authenticated mode only: the guard that identifies the caller (null for the
    // application's default guard) and the Gate ability the caller must hold. Any
    // signed-in account of that guard, such as a customer, would otherwise read pages,
    // so authenticated mode refuses every request until an ability is configured.
    'access_guard' => env('CAPELL_AGENT_DELIVERY_ACCESS_GUARD'),
    'access_ability' => env('CAPELL_AGENT_DELIVERY_ACCESS_ABILITY'),

    'public_pages' => [
        'auth_middleware' => null,
        'cache_max_age_seconds' => 300,
        'chunk_max_recommended_chunks' => 40,
        'chunk_overlap_words' => 30,
        'chunk_target_words' => 160,
        'rate_limit_middleware' => 'throttle:capell-agent-delivery',
        'rate_limit_per_minute' => 60,
        'max_candidate_sites' => 50,
        'middleware' => [],
    ],
];
