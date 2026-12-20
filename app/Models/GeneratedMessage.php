<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GeneratedMessage extends Model
{
    protected $fillable = [
        'user_id',
        'contact_id',
        'email',
        'instruction',
        'tone',
        'length',
        'personalization_mode', // 'recommended' | 'manual'
        'selected_context',      // JSON snapshot of the context used at generation time
        'subject',
        'body',
        'provider',
        'model',
        'credit_transaction_id',
    ];

    protected $casts = [
        'selected_context' => 'array',
    ];

    /**
     * The user who generated this message.
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * The contact/person this message targets (people.id is a UUID string).
     */
    public function contact(): BelongsTo
    {
        return $this->belongsTo(Person::class, 'contact_id');
    }

    /**
     * The credit expenditure that paid for this generation.
     */
    public function creditTransaction(): BelongsTo
    {
        return $this->belongsTo(CreditTransaction::class, 'credit_transaction_id');
    }
}
