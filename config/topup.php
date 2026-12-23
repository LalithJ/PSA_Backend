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

];
