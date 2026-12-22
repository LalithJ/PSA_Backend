<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * A reserved credit (two-phase: held -> captured | released).
 *
 * @property int    $id
 * @property int    $user_id
 * @property string $wallet
 * @property string $source      monthly|topup (wallet the hold came from)
 * @property int    $amount
 * @property string $status      held|captured|released
 * @property string $holdable_type
 * @property int    $holdable_id
 * @property string|null $reference_id
 * @property int|null $credit_transaction_id
 * @property int|null $release_transaction_id
 * @property \Illuminate\Support\Carbon|null $expires_at
 * @property \Illuminate\Support\Carbon|null $captured_at
 * @property \Illuminate\Support\Carbon|null $released_at
 */
class CreditHold extends Model
{
    protected $fillable = [
        'user_id',
        'wallet',
        'source',
        'amount',
        'status',
        'holdable_type',
        'holdable_id',
        'reference_id',
        'description',
        'credit_transaction_id',
        'release_transaction_id',
        'expires_at',
        'captured_at',
        'released_at',
    ];

    protected $casts = [
        'amount' => 'integer',
        'expires_at' => 'datetime',
        'captured_at' => 'datetime',
        'released_at' => 'datetime',
    ];

    public const STATUS_HELD = 'held';
    public const STATUS_CAPTURED = 'captured';
    public const STATUS_RELEASED = 'released';

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function holdable(): MorphTo
    {
        return $this->morphTo();
    }

    public function creditTransaction(): BelongsTo
    {
        return $this->belongsTo(CreditTransaction::class, 'credit_transaction_id');
    }

    public function releaseTransaction(): BelongsTo
    {
        return $this->belongsTo(CreditTransaction::class, 'release_transaction_id');
    }
}
