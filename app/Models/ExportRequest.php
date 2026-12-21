<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class ExportRequest extends Model
{
    protected $table = 'export_requests';
    protected $keyType = 'string';
    public $incrementing = false;

    protected $fillable = [
        'id',
        'user_id',
        'search_id',
        'format',      // enum: 'csv', 'pdf', 'excel'
        'status',      // enum: 'pending', 'processing', 'completed', 'failed'
        'download_url',
        'file_path',
        'completed_at'
    ];

    protected $casts = [
        'completed_at' => 'datetime',
    ];

    /**
     * Handle UUID generation for the export request record.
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
     * The specific search result set that this export is generated from.
     */
    public function search(): BelongsTo
    {
        return $this->belongsTo(SearchHistory::class, 'search_id');
    }
}
