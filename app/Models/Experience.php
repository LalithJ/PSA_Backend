<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class Experience extends Model
{
    protected $table = 'experience';
    protected $keyType = 'string';
    public $incrementing = false;

    protected $fillable = [
        'id',
        'person_id',
        'company',
        'position',
        'start_date',
        'end_date',
        'description',
        'current'
    ];

    protected $casts = [
        'start_date' => 'date',
        'end_date' => 'date',
        'current' => 'boolean',
    ];

    /**
     * Handle UUID generation for the experience record.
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
