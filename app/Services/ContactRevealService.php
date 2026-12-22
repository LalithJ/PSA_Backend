<?php

namespace App\Services;

use App\Models\MyContact;
use App\Models\Person;
use App\Models\RevealedContact;

/**
 * Shared contact-reveal primitives used by the HTTP controller AND the
 * server-side reconciler (email-scraper:reconcile), so a reveal finalized
 * without a browser produces exactly the same rows as one finalized by the UI.
 */
class ContactRevealService
{
    public function __construct(private ContactMessageContextBuilder $contextBuilder)
    {
    }

    /**
     * True when the person actually carries a revealable value. PHP's
     * !empty() treats the JSON-encoded empties ('[]', '""', 'null') and
     * whitespace as values, which charged a credit and returned '[]'.
     */
    public function hasContactValue(Person $person, string $type): bool
    {
        if ($type === 'email') {
            $emails = array_filter(
                $this->contextBuilder->emailsFor($person),
                fn ($e) => !in_array($e, ['""', 'null'], true),
            );

            return $emails !== [];
        }

        $value = trim((string) $person->{$type});

        // '0' is a placeholder (PHP's empty('0') was true in the old gate), so
        // it must stay a discovery trigger, not a charged reveal (F2).
        return $value !== '' && !in_array($value, ['0', '[]', '""', 'null'], true);
    }

    /**
     * Write the reveal rows for a paid (or captured) reveal: the per-type
     * RevealedContact record (which unlocks the value) and the MyContact sync.
     * Callers must have already reserved/charged the credit.
     */
    public function createRevealRecords(int $userId, Person $person, string $type, ?int $creditTransactionId): void
    {
        RevealedContact::create([
            'user_id' => $userId,
            'person_id' => $person->id,
            'type' => $type,
            'credit_transaction_id' => $creditTransactionId,
        ]);

        MyContact::updateOrCreate(
            [
                'user_id' => $userId,
                'person_id' => $person->id,
            ],
            [
                'source' => 'reveal',
                'is_revealed' => true,
                'revealed_at' => now(),
            ]
        );
    }
}
