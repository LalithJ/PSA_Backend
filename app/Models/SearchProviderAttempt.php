<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One provider attempt/chain-link for a SearchJob (Search-Jobs top-level layer).
 *
 * Records each provider our orchestrator tries for a job (own_api/anysite/etc.)
 * with its own idempotency key + provider reference and per-attempt outcome, so
 * the layered model is ready for fallback/chaining without a schema change. Not
 * yet exercised at build time (L4 wires a single OurScraperProvider attempt).
 */
class SearchProviderAttempt extends Model
{
    protected $table = 'search_provider_attempts';

    protected $fillable = [
        'search_job_uuid',
        'provider',
        'sequence',
        'status',
        'outcome',
        'provider_reference',
        'idempotency_key',
        'progress',
        'usable_results_count',
        'started_at',
        'completed_at',
        'last_synced_at',
        'error_code',
        'error_message',
        'metadata',
    ];

    protected $attributes = [
        'status' => 'pending',
        'sequence' => 1,
        'progress' => 0,
        'usable_results_count' => 0,
    ];

    protected $casts = [
        'metadata' => 'array',
        'progress' => 'integer',
        'usable_results_count' => 'integer',
        'sequence' => 'integer',
        'started_at' => 'datetime',
        'completed_at' => 'datetime',
        'last_synced_at' => 'datetime',
    ];

    public function searchJob(): BelongsTo
    {
        return $this->belongsTo(SearchJob::class, 'search_job_uuid', 'uuid');
    }
}
