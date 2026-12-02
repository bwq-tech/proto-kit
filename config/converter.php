<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Record Retention Days
    |--------------------------------------------------------------------------
    | Conversions older than this many days will be soft-deleted and become
    | inaccessible from both the history drawer and subscription endpoints.
    */
    'retention_days' => (int) env('CONVERSION_RETENTION_DAYS', 7),

    /*
    |--------------------------------------------------------------------------
    | Input Limits
    |--------------------------------------------------------------------------
    */
    'max_proxies' => (int) env('CONVERSION_MAX_PROXIES', 2000),
    'max_input_bytes' => (int) env('CONVERSION_MAX_INPUT_BYTES', 524288),
];
