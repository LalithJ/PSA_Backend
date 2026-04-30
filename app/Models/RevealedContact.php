<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RevealedContact extends Model
{
    protected $fillable = [
        'user_id',
        'person_id',
        'type', // 'email' or 'phone'
        'credit_transaction_id', // Link to the specific deduction
    ];

    /**
     * The user who unlocked this contact.
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * The specific person (from the B2B dataset) being revealed.
     */
    public function person(): BelongsTo
    {
        return $this->belongsTo(Person::class, 'person_id');
    }

    /**
     * The transaction record showing how this reveal was paid for.
     */
    public function transaction(): BelongsTo
    {
        return $this->belongsTo(CreditTransaction::class, 'credit_transaction_id');
    }
}
