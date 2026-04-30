<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class MyContact extends Model
{
    protected $table = 'my_contacts';
    protected $keyType = 'string';
    public $incrementing = false;

    protected $fillable = [
        'id',
        'user_id',
        'person_id',
        'source',       // 'manual' or 'reveal'
        'is_revealed',
        'revealed_at'
    ];

    protected $casts = [
        'is_revealed' => 'boolean',
        'revealed_at' => 'datetime',
    ];

    /**
     * Boot function to automatically generate a UUID for the record ID.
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

    /**
     * The user who saved this contact.
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * The specific person from the B2B dataset.
     */
    public function person(): BelongsTo
    {
        return $this->belongsTo(Person::class, 'person_id');
    }
}