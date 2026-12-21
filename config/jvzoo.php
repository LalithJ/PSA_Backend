<?php

return [

    /*
    |--------------------------------------------------------------------------
    | JVZoo IPN
    |--------------------------------------------------------------------------
    |
    | Accounts are onboarded by the JVZoo IPN. The secret comes from the JVZoo
    | seller account (My Account -> JVZIPN secret key). Never commit a real value.
    |
    */

    'ipn_secret' => (string) env('JVZOO_IPN_SECRET', ''),

    // Ops alert recipient for payment dead-letters (empty => Log::error fallback).
    'ops_email' => env('OPS_ALERT_EMAIL'),

    /*
    |--------------------------------------------------------------------------
    | Product -> plan mapping
    |--------------------------------------------------------------------------
    |
    | Keyed by the JVZoo product id (cproditem). Real ids are configured in
    | production .env / config — the values below are placeholders for the
    | campaign catalog:
    |
    |   starter  : trial $3 for 7 days, then $9/month (initial_days = 7)
    |   pro      : $39/month (initial_days = 0)
    |   enterprise: $79/month, outside the trial funnel (initial_days = 0)
    |
    | initial_days : days granted on SALE (trial length; 0 = none)
    | renewal_days : days added on BILL; null = never renews (no rebill expected)
    | grace_days   : days after expiry during which access is still allowed
    |
    */

    'products' => [
        // A product is a TRIAL when initial_days > 0 (SALE expiry = now + initial_days).
        // renewal_days = null means "never renews" (one-time / trial that ends),
        // so a BILL for it is flagged. price is the configured display price.
        // 'PRODUCT_ID_STARTER_TRIAL' => ['plan' => 'starter', 'initial_days' => 7, 'renewal_days' => null, 'grace_days' => 0, 'price' => 3.00],
        // 'PRODUCT_ID_STARTER_MONTHLY' => ['plan' => 'starter', 'initial_days' => 0, 'renewal_days' => 30, 'grace_days' => 0, 'price' => 9.00],
        // 'PRODUCT_ID_PRO' => ['plan' => 'pro', 'initial_days' => 0, 'renewal_days' => 30, 'grace_days' => 0, 'price' => 39.00],
        // 'PRODUCT_ID_ENTERPRISE' => ['plan' => 'enterprise', 'initial_days' => 0, 'renewal_days' => 30, 'grace_days' => 0, 'price' => 79.00],
    ],

    // Grace days used when the user's plan has no product mapping.
    'default_grace_days' => (int) env('JVZOO_GRACE_DAYS', 0),

    // Plan ranking for "a lower-tier event never downgrades a higher tier".
    'plan_tiers' => [
        'starter' => 1,
        'pro' => 2,
        'enterprise' => 3,
    ],

    // Frontend page the set-password e-mail links to (SPA adds the query string).
    'set_password_url' => env('SET_PASSWORD_URL', rtrim((string) env('FRONTEND_URL', ''), '/') . '/set-password'),

];
