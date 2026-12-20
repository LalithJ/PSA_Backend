<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * A user-facing advanced-search job (Search-Jobs top-level layer, L1a/L4).
 *
 * Created ONLY on a genuine NEW-identity people miss (a people-hit resolves
 * locally and never triggers a search job). Owns the public UUID the frontend
 * polls; tracks lifecycle via native scraper terminal states which Laravel maps
 * to succeeded/no_results/failed (never fabricates scraper progress).
 */
class SearchJob extends Model
{
    protected $table = 'search_jobs';

    protected $primaryKey = 'uuid';
    public $incrementing = false;
    protected $keyType = 'string';

    public const STATUS_PENDING = 'pending';
    public const STATUS_RUNNING = 'running';
    public const STATUS_SUCCEEDED = 'succeeded';
    public const STATUS_NO_RESULTS = 'no_results';
    public const STATUS_FAILED = 'failed';
    public const STATUS_TIMED_OUT = 'timed_out';
    public const STATUS_CANCELLED = 'cancelled';
    public const STATUS_SUPERSEDED = 'superseded';

    public const TERMINAL = [
        self::STATUS_SUCCEEDED,
        self::STATUS_NO_RESULTS,
        self::STATUS_FAILED,
        self::STATUS_TIMED_OUT,
        self::STATUS_CANCELLED,
        self::STATUS_SUPERSEDED,
    ];

    protected $fillable = [
        'uuid',
        'user_id',
        'name',
        'title',
        'company',
        'location',
        'fingerprint',
        'active_fingerprint',
        'status',
        'progress',
        'current_provider',
        'current_attempt_id',
        'current_message',
        'result_count',
        'search_type',
        'search_params',
        'error_summary',
        'started_at',
        'completed_at',
    ];

    protected $attributes = [
        'status' => self::STATUS_PENDING,
        'progress' => 0,
        'result_count' => 0,
        'search_type' => 'people',
    ];

    protected $casts = [
        'search_params' => 'array',
        'progress' => 'integer',
        'result_count' => 'integer',
        'started_at' => 'datetime',
        'completed_at' => 'datetime',
    ];

    protected static function boot(): void
    {
        parent::boot();
        static::creating(function (Model $model) {
            if (empty($model->uuid)) {
                $model->uuid = (string) Str::uuid();
            }
        });
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function attempts(): HasMany
    {
        return $this->hasMany(SearchProviderAttempt::class, 'search_job_uuid', 'uuid')
            ->orderBy('sequence');
    }

    public function currentAttempt(): BelongsTo
    {
        return $this->belongsTo(SearchProviderAttempt::class, 'current_attempt_id');
    }

    public function subscribers(): HasMany
    {
        return $this->hasMany(SearchJobSubscriber::class, 'search_job_uuid', 'uuid');
    }

    public function isTerminal(): bool
    {
        return in_array($this->status, self::TERMINAL, true);
    }
}
