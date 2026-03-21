<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SearchHistory extends Model
{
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
    ];

    protected $table = 'search_history';
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function exportRequests(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(ExportRequest::class, 'search_id');
    }
}
