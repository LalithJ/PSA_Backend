<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ScraperJob extends Model
{
    // Use 'id' as the internal PK, but we'll often query by 'job_uuid'
    protected $fillable = [
        'user_id',
        'job_uuid',
        'name',
        'title',
        'company',
        'location',
        'search_type',
        'search_params',
        'match_type',
        'status',
        'error_message',
        'progress',
        'started_at',
        'completed_at',
    ];

    protected $casts = [
        'search_params' => 'array',
        'started_at' => 'datetime',
        'completed_at' => 'datetime',
    ];

    /**
     * Relationship: One job can find many leads.
     */
    public function leads(): HasMany
    {
        return $this->hasMany(Lead::class, 'job_uuid', 'job_uuid');
    }

    /**
     * Users (other than the owner) that are monitoring this shared scraper job.
     * Used by the job-subscription dedup so an identical search across users
     * reuses this job instead of spawning a duplicate. See ScraperJobSubscriber.
     */
    public function subscribers()
    {
        return $this->hasMany(ScraperJobSubscriber::class, 'job_uuid', 'job_uuid');
    }

    /**
     * Route Key: Use job_uuid instead of ID in URLs for better security/cleanliness.
     */
    public function getRouteKeyName(): string
    {
        return 'job_uuid';
    }
}
