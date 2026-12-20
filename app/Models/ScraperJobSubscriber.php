<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A user who is "watching" a shared scraper job (a job created by another user
 * for an IDENTICAL search). Lets multiple users poll the same in-flight job's
 * progress instead of each triggering their own duplicate scraper job.
 */
class ScraperJobSubscriber extends Model
{
    protected $table = 'scraper_job_subscribers';

    protected $fillable = [
        'job_uuid',
        'user_id',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function scraperJob(): BelongsTo
    {
        return $this->belongsTo(ScraperJob::class, 'job_uuid', 'job_uuid');
    }
}
