<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Lead extends Model
{
    // 1. Tell Laravel the Primary Key is a string (slug)
    protected $primaryKey = 'linkedin_slug';
    public $incrementing = false;
    protected $keyType = 'string';

    protected $fillable = [
        'linkedin_slug',
        'job_uuid',
        'linkedin_url',
        'source_name',
        'serp_image',
        'apollo_id',
        'full_data',
        'skills_json',
        'status',
        'last_enriched_at',
        'retry_count',
    ];

    // 2. Cast JSON columns to arrays automatically
    protected $casts = [
        'full_data' => 'array',
        'skills_json' => 'array',
        'last_enriched_at' => 'datetime',
    ];

    /**
     * Relationship: A lead belongs to the search job that found it.
     */
    public function job(): BelongsTo
    {
        return $this->belongsTo(ScraperJob::class, 'job_uuid', 'job_uuid');
    }
}
