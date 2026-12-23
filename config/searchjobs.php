<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Provider (OurScraperProvider) HTTP target
    |--------------------------------------------------------------------------
    |
    | Connects Laravel to the standalone scraper API. Local dev default is the
    | co-located server; override in prod to the Apache2-reverse-proxied host
    | + port with the same internal token.
    */
    'base_url' => env('SEARCH_JOBS_BASE_URL', 'http://127.0.0.1:9800'),
    'endpoint_start' => '/internal/scraper-searches',
    'timeout' => (int) env('SEARCH_JOBS_PROVIDER_TIMEOUT', 15), // per-provider safety trip (seconds)
    'token' => env('SEARCH_JOBS_PROVIDER_TOKEN', env('SCRAPER_INTERNAL_TOKEN', '')),

    /*
    |--------------------------------------------------------------------------
    | Provider service (psa_api_layer) - Laravel's SINGLE provider client (7a)
    |--------------------------------------------------------------------------
    |
    | The Python provider service owns provider order/fallback + all vendor I/O.
    | Laravel sends ONLY criteria; the service resolves its configured order.
    | These keys are kept SEPARATE from the scraper keys above so the old
    | OurScraperProvider + config stay intact for rollback (see
    | docs/provider-service-integration.md).
    */
    'provider_service_base_url' => env('PROVIDER_SERVICE_BASE_URL', 'http://127.0.0.1:9900'),
    'provider_service_timeout' => (int) env('PROVIDER_SERVICE_TIMEOUT', 15),
    'provider_service_token' => env('PROVIDER_SERVICE_TOKEN', env('API_LAYER_INTERNAL_TOKEN', '')),

    // The client used by SearchJobService/SearchJobRunner. Swapping this value is the
    // 7a rollback lever (set to OurScraperProvider::class to revert).
    'provider_client' => env('SEARCH_JOBS_PROVIDER_CLIENT', \App\Services\SearchJobs\PythonProviderServiceClient::class),

    /*
    |--------------------------------------------------------------------------
    | Provider codes / terminology
    |--------------------------------------------------------------------------
    */
    'own_api_provider' => 'own_api',

    /*
    |--------------------------------------------------------------------------
    | Reconciler (L4 runner) defaults
    |--------------------------------------------------------------------------
    */
    // Fence stuck active jobs to failed. Must stay ABOVE the provider service's own
    // job timeout (psa_api_layer JOB_MAX_WAIT_SEC = 1800 s) plus a margin for submit
    // latency and poll cadence, otherwise a legitimate long search is cut off before
    // the service reports its terminal state. Observed max on the dev DB: 450 s.
    'stale_job_age_seconds' => (int) env('SEARCH_JOBS_STALE_AGE', 60 * 40), // 2400 s (40 min)

    // Importer failures are counted on the attempt; the job fails terminally
    // after this many consecutive failed import ticks (a poison record cannot
    // replay forever).
    'import_failure_limit' => (int) env('SEARCH_JOBS_IMPORT_FAILURE_LIMIT', 3),
];
