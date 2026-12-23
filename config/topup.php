<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Direct top-up add
    |--------------------------------------------------------------------------
    |
    | A top-up package with payment_gateway_required = false normally needs a
    | real payment before credits are added. Direct crediting (no payment) is
    | refused unless this flag is on or the caller is an admin (ADMIN_EMAILS).
    | Keep this false in production; tests/dev may turn it on explicitly.
    |
    */

    'allow_direct_add' => (bool) env('TOPUP_ALLOW_DIRECT_ADD', false),

    /*
    |--------------------------------------------------------------------------
    | Stripe one-time price ids for the final top-up catalog
    |--------------------------------------------------------------------------
    |
    | Keyed by "wallet:credits". A top-up package is active only when its id
    | is non-empty (see TopupPackageSeeder). Leave blank until the price exists
    | in Stripe (test mode first, then live).
    |
    */

    'prices' => [
        'reveal:50' => env('STRIPE_TOPUP_PRICE_REVEAL_50'),
        'reveal:100' => env('STRIPE_TOPUP_PRICE_REVEAL_100'),
        'reveal:300' => env('STRIPE_TOPUP_PRICE_REVEAL_300'),
        'reveal:1000' => env('STRIPE_TOPUP_PRICE_REVEAL_1000'),
        'ai_gen:200' => env('STRIPE_TOPUP_PRICE_AI_GEN_200'),
        'ai_gen:600' => env('STRIPE_TOPUP_PRICE_AI_GEN_600'),
        'ai_gen:2000' => env('STRIPE_TOPUP_PRICE_AI_GEN_2000'),
    ],

];
