<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ExportRequest extends Model
{
    protected $keyType = 'string';
    public $incrementing = false;

    protected $fillable = [
        'id',
        'user_id',
        'search_id',
        'format',
        'status',
        'download_url',
        'completed_at'
    ];

    protected $casts = [
        'completed_at' => 'datetime',
    ];

    protected $table = 'export_requests';
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function search(): BelongsTo
    {
        return $this->belongsTo(SearchHistory::class, 'search_id');
    }
}
