<?php

namespace App\Models;

use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens;

    protected $fillable = [
        'name',
        'email',
        'password',
        'credits',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected $casts = [
        'email_verified_at' => 'datetime',
        'password' => 'hashed',
    ];

    public function profile(): HasOne
    {
        return $this->hasOne(UserProfile::class, 'user_id');
    }

    public function searchHistory(): HasMany
    {
        return $this->hasMany(SearchHistory::class, 'user_id');
    }

    public function exportRequests(): HasMany
    {
        return $this->hasMany(ExportRequest::class, 'user_id');
    }

    public function connections(): HasMany
    {
        return $this->hasMany(Connection::class, 'user_id');
    }

    public function revealedContacts(): HasMany
    {
        return $this->hasMany(RevealedContact::class, 'user_id');
    }
}
