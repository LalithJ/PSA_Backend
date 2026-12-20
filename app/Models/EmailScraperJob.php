<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class EmailScraperJob extends Model
{
    use HasFactory;

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'job_uuid',
        'user_id',
        'status',
        'progress',
        'error_message',
        'search_params',
        'search_type',
        'match_type',
        'started_at',
        'completed_at'
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'search_params' => 'array',
        'progress' => 'integer',
        'started_at' => 'datetime',
        'completed_at' => 'datetime',
    ];

    /**
     * Get the user that owns the job.
     */
    public function user()
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Get the leads associated with this email scraper job.
     *
     * Leads are keyed by job_uuid (not scraper_job_id, which references the
     * separate scraper_jobs table).
     */
    public function leads()
    {
        return $this->hasMany(Lead::class, 'job_uuid', 'job_uuid');
    }
}