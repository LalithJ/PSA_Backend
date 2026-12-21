<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Stripe Checkout Redirect URLs
    |--------------------------------------------------------------------------
    |
    | Stripe Checkout is hosted by Stripe; after payment it redirects the
    | browser back to these success/cancel URLs. `base_url` defaults to the
    | configured frontend origin (FRONTEND_URL) so the user lands back on the
    | credits page (or plans page) of the SPA.
    |
    */

    'base_url' => env('FRONTEND_URL', env('APP_URL', 'http://localhost')),

    // Redirect paths. Defaults keep checkout usable when the env keys are
    // unset (previously null -> redirect became just the base URL).
    'success_url' => env('STRIPE_SUCCESS_URL', '/credits'),

    'cancel_url' => env('STRIPE_CANCEL_URL', '/credits'),

    // Subscription checkout redirects. Default to the plans page.
    'success_url_subscription' => env('STRIPE_SUCCESS_URL_SUBSCRIPTION', '/plans'),

    'cancel_url_subscription' => env('STRIPE_CANCEL_URL_SUBSCRIPTION', '/plans'),

    // Optional absolute overrides; when empty the base_url + path is used.
    'success_url_absolute' => env('STRIPE_SUCCESS_URL_ABSOLUTE'),

    'cancel_url_absolute' => env('STRIPE_CANCEL_URL_ABSOLUTE'),

    'success_url_absolute_subscription' => env('STRIPE_SUCCESS_URL_ABSOLUTE_SUBSCRIPTION'),

    'cancel_url_absolute_subscription' => env('STRIPE_CANCEL_URL_ABSOLUTE_SUBSCRIPTION'),

];
