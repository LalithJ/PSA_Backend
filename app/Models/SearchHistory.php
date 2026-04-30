<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class SearchHistory extends Model
{
    protected $table = 'search_history';
    protected $keyType = 'string';
    public $incrementing = false;

    protected $fillable = [
        'id',
        'user_id',
        'query',
        'filters',
        'results_count'
    ];

    protected $casts = [
        'filters' => 'array',
        'results_count' => 'integer',
    ];

    /**
     * Handle UUID generation for the search history record.
     */
    protected static function boot()
    {
        parent::boot();
        static::creating(function ($model) {
            if (empty($model->id)) {
                $model->id = (string) Str::uuid();
            }
        });
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * Export requests generated specifically from this search result set.
     */
    public function exportRequests(): HasMany
    {
        return $this->hasMany(ExportRequest::class, 'search_id');
    }
}
