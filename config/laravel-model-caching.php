<?php

return [
    'cache-prefix' => '',

    'enabled' => env('MODEL_CACHE_ENABLED', true),

    'use-database-keying' => env('MODEL_CACHE_USE_DATABASE_KEYING', true),

    'store' => env('MODEL_CACHE_STORE'),

    'fallback-to-database' => env('MODEL_CACHE_FALLBACK_TO_DB', false),

    'ttl' => env('MODEL_CACHE_TTL'),

    'l1-memory' => env('MODEL_CACHE_L1_MEMORY', true),

    'l1-max-entries' => (int) env('MODEL_CACHE_L1_MAX_ENTRIES', 500),

    'compression-threshold' => (int) env('MODEL_CACHE_COMPRESSION_THRESHOLD', 4_096),

    'stampede-lock-seconds' => (int) env('MODEL_CACHE_STAMPEDE_LOCK_SECONDS', 0),

    'excluded-paths' => array_values(array_filter(array_map(
        static fn (string $path): string => trim($path),
        explode(',', (string) env('MODEL_CACHE_EXCLUDED_PATHS', '')),
    ))),
];
