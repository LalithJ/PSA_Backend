<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A user who is "watching"/sharing a SearchJob (top-level dedup pivot).
 *
 * Purpose (verified against current code): DEDUP + sharing. When user B runs a
 * search identical to an ACTIVE search_job owned by user A, we do NOT create a
 * second job — we subscribe B to A's existing job (keyed by its public uuid) so
 * both can poll the SAME job_uuid and it is not inserted into search_jobs twice.
 * UUID linkage matches the existing ScraperJobSubscriber convention and the
 * frontend's uuid-only poll contract.
 */
class SearchJobSubscriber extends Model
{
    protected $table = 'search_job_subscribers';

    protected $fillable = [
        'search_job_uuid',
        'user_id',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function searchJob(): BelongsTo
    {
        return $this->belongsTo(SearchJob::class, 'search_job_uuid', 'uuid');
    }
}
