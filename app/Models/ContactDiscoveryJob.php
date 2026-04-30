<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ContactDiscoveryJob extends Model
{
    protected $table = 'contact_discovery_jobs';

    protected $fillable = [
        'person_id',
        'user_id',
        'type',           // enum: 'email', 'phone'
        'status',         // enum: 'pending', 'processing', 'completed', 'failed'
        'error_message',
    ];

    protected $casts = [
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    /**
     * The user who initiated the discovery request.
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * The person whose contact details are being discovered.
     */
    public function person(): BelongsTo
    {
        return $this->belongsTo(Person::class, 'person_id');
    }
}
