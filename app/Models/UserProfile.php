<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class UserProfile extends Model
{
    protected $keyType = 'string';
    public $incrementing = false;

    protected $fillable = [
        'id', // ✅ ADD THIS - UUID primary key
        'user_id',
        'email',
        'first_name',
        'last_name',
        'avatar_url',
        'bio',
        'phone',
        'location',
        'role',
        'subscription_plan',
        'subscription_expires_at',
        'last_login_at'
    ];

    protected $casts = [
        'subscription_expires_at' => 'datetime',
        'last_login_at' => 'datetime',
    ];

    protected $table = 'user_profiles';
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
