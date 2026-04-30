<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class Education extends Model
{
    protected $table = 'education';
    protected $keyType = 'string';
    public $incrementing = false;

    protected $fillable = [
        'id',
        'person_id',
        'institution',
        'degree',
        'field',
        'start_date',
        'end_date',
        'gpa'
    ];

    protected $casts = [
        'start_date' => 'date',
        'end_date' => 'date',
        'gpa' => 'decimal:2',
    ];

    /**
     * Handle UUID generation for the education record.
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

    public function person(): BelongsTo
    {
        return $this->belongsTo(Person::class, 'person_id');
    }
}
