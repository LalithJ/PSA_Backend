<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Person extends Model
{
    protected $keyType = 'string';
    public $incrementing = false;

    protected $fillable = [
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

    // Specify the exact table name since it's not plural
    protected $table = 'people';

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

    public function revealedBy(): HasMany
    {
        return $this->hasMany(RevealedContact::class, 'person_id');
    }
}
