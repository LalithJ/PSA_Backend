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
    |   463081   : the ONE live product "Dissemify - B2B Lead Intelligence & AI
    |              Prospecting Platform (Dissemify SaaS) (Compliance)" —
    |              $3 trial for 7 days, then $15/month starter rebill
    |              (initial_days = 7, renewal_days = 30, price = 15.00)
    |   pro      : $39/month (initial_days = 0) — LIVE product 470785 (JVZoo
    |              $39/month upsell; its SALE carries the Starter receipt in
    |              cupsellreceipt)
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
        // so a BILL for it is flagged. price is the configured display price
        // (the base plan monthly cost; BILL renews at that cost).
        //
        // IMPORTANT: a REBILLING trial product (trial that converts to a monthly
        // charge) MUST set renewal_days = 30 — otherwise a BILL is flagged as
        // non_rebilling_product (it still renews for default_renewal_days, but
        // the flag is an ops error signal). grace_days should be >= 3 so a
        // failed rebill (JVZoo retries 3x over 7 days) does not lock the
        // customer out before the retries finish.
        //
        // LIVE product (owner, 2026-12-22): one product, $3 trial -> $15/month
        // starter rebill. The plan renews monthly at the base plan cost.
        '463081' => ['plan' => 'starter', 'initial_days' => 7, 'renewal_days' => 30, 'grace_days' => 3, 'price' => 15.00],
        // LIVE product (owner, 2026-12-22): Pro, $39/month upsell (no trial).
        '470785' => ['plan' => 'pro', 'initial_days' => 0, 'renewal_days' => 30, 'grace_days' => 3, 'price' => 39.00],
        // 'PRODUCT_ID_ENTERPRISE' => ['plan' => 'enterprise', 'initial_days' => 0, 'renewal_days' => 30, 'grace_days' => 3, 'price' => 79.00],
    ],

    // Grace days used when the user's plan has no product mapping.
    'default_grace_days' => (int) env('JVZOO_GRACE_DAYS', 0),

    // Renewal period used by BILL when the product's renewal_days is null
    // (config mismatch — flagged, but a paying customer is still renewed).
    'default_renewal_days' => 30,

    // Plan ranking for "a lower-tier event never downgrades a higher tier".
    'plan_tiers' => [
        'starter' => 1,
        'pro' => 2,
        'enterprise' => 3,
    ],

    // Frontend page the set-password e-mail links to (SPA adds the query string).
    'set_password_url' => (string) (env('SET_PASSWORD_URL')
        ?: rtrim((string) (env('FRONTEND_URL') ?: env('APP_URL', 'http://localhost')), '/')
        . '/set-password'),

];
