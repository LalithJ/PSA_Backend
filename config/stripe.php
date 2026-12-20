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

    'base_url' => env('FRONTEND_URL', env('APP_URL')),

    'success_url' => env('STRIPE_SUCCESS_URL'),

    'cancel_url' => env('STRIPE_CANCEL_URL'),

    // Subscription checkout redirects. Default to the plans page.
    'success_url_subscription' => env('STRIPE_SUCCESS_URL_SUBSCRIPTION'),

    'cancel_url_subscription' => env('STRIPE_CANCEL_URL_SUBSCRIPTION'),

];
