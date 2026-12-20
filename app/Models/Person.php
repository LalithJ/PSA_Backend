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
        'last_updated',
        'country_code',
        'connections',
        'followers',
        'influencer',
    ];

    protected $casts = [
        'skills' => 'array',
        'last_updated' => 'datetime',
        'connections' => 'integer',
        'followers' => 'integer',
        'influencer' => 'boolean',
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
        // Current role first, then past roles (oldest last). Without this the DB
        // returns rows in undefined/insertion order (2026-08-30: current Upwork
        // was rendering AFTER the past oDesk/Google role).
        return $this->hasMany(Experience::class, 'person_id')->orderBy('current', 'desc');
    }

    public function education(): HasMany
    {
        return $this->hasMany(Education::class, 'person_id')->orderBy('start_date');
    }

    public function socialProfiles(): HasMany
    {
        return $this->hasMany(SocialProfile::class, 'person_id');
    }

    public function languages(): HasMany
    {
        return $this->hasMany(Language::class, 'person_id');
    }

    public function certifications(): HasMany
    {
        return $this->hasMany(Certification::class, 'person_id');
    }

    public function projects(): HasMany
    {
        return $this->hasMany(Project::class, 'person_id');
    }

    public function publications(): HasMany
    {
        return $this->hasMany(Publication::class, 'person_id');
    }

    public function volunteerExperience(): HasMany
    {
        return $this->hasMany(VolunteerExperience::class, 'person_id');
    }

    public function honorsAndAwards(): HasMany
    {
        return $this->hasMany(HonorAward::class, 'person_id');
    }

    public function recommendations(): HasMany
    {
        return $this->hasMany(Recommendation::class, 'person_id');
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
