<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class Person extends Model
{
    protected $table = 'people';
    protected $keyType = 'string';
    public $incrementing = false;

    protected $fillable = [
        'id', // Added for UUID consistency
        'first_name',
        'last_name',
        'email',
        'phone',
        'company',
        'position',
        'location',
        'linkedin_url',
        'avatar_url',
        'bio',
        'skills',
        'last_updated'
    ];

    protected $casts = [
        'skills' => 'array',
        'last_updated' => 'datetime',
    ];

    /**
     * Ensure UUID is generated if not provided during manual insertion.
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

    public function experiences(): HasMany
    {
        return $this->hasMany(Experience::class, 'person_id');
    }

    public function education(): HasMany
    {
        return $this->hasMany(Education::class, 'person_id');
    }

    public function socialProfiles(): HasMany
    {
        return $this->hasMany(SocialProfile::class, 'person_id');
    }

    public function connections(): HasMany
    {
        return $this->hasMany(Connection::class, 'person_id');
    }

    /**
     * Users who have spent credits to reveal this person's contact info.
     */
    public function revealedBy(): HasMany
    {
        return $this->hasMany(RevealedContact::class, 'person_id');
    }
}
