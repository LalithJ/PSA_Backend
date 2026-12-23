<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Reveal credit hold TTL
    |--------------------------------------------------------------------------
    |
    | How long a background enrichment reservation (credit_holds row) may stay
    | open before `email-scraper:reconcile` releases it and marks the job as
    | timed out. The enrichment worker (external) picks a job within ~3s; the
    | upstream APIs can take up to ~5 minutes (300s request timeout + retry
    | sleeps), so 15 minutes is the default safety margin.
    |
    */

    'reveal_hold_ttl_minutes' => (int) env('REVEAL_HOLD_TTL_MINUTES', 15),

    // AI generation reservation TTL (reserve -> provider call -> capture/release).
    'ai_hold_ttl_minutes' => (int) env('AI_HOLD_TTL_MINUTES', 10),

];

