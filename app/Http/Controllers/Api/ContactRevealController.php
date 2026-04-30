<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\RevealedContact;
use App\Models\MyContact;
use App\Models\Person;
use App\Models\CreditTransaction;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class ContactRevealController extends Controller
{
    public function store(Request $request, $personId): \Illuminate\Http\JsonResponse
    {
        $request->validate(['type' => 'required|in:email,phone']);

        $user = $request->user();
        $type = $request->type;

        $person = Person::findOrFail($personId);
        $contactValue = $person->{$type};
        $cost = 1;

        $totalCredits = $user->monthly_credits + $user->topup_credits;

        // If contact exists already in DB
        if (!empty($contactValue)) {

            $actualCost = $cost;

            if ($totalCredits < $actualCost) {
                return $this->insufficientCreditsResponse($totalCredits, $actualCost);
            }

            return $this->processReveal($user->id, $person, $type, $actualCost, $contactValue);
        }

        // No data yet → discovery flow
        if ($totalCredits < $cost) {
            return $this->insufficientCreditsResponse($totalCredits, $cost);
        }

        return response()->json([
            'status' => 'processing',
            'message' => 'Credits verified. Discovery in progress...'
        ], 202);
    }

    /**
     * SAFE REVEAL LOGIC (CONCURRENCY SAFE)
     */
    private function processReveal($userId, $person, $type, $cost, $value)
    {
        return DB::transaction(function () use ($userId, $person, $type, $cost, $value) {

            // ✅ LOCK USER ROW
            $user = User::where('id', $userId)
                ->lockForUpdate()
                ->first();

            if (!$user) {
                return response()->json(['message' => 'User not found'], 404);
            }

            // 🔒 STRICT DUPLICATE PREVENTION (NOW SAFE)
            $alreadyRevealed = RevealedContact::where('user_id', $user->id)
                ->where('person_id', $person->id)
                ->where('type', $type)
                ->lockForUpdate()
                ->exists();

            if ($alreadyRevealed) {
                return response()->json(['value' => $value]);
            }

            // 💳 CREDIT CHECK
            $availableCredits = $user->monthly_credits + $user->topup_credits;

            if ($availableCredits < $cost) {
                return response()->json([
                    'message' => 'Insufficient credits.',
                    'required' => $cost,
                    'current' => $availableCredits,
                ], 403);
            }

            // 💳 DEDUCTION LOGIC
            if ($user->monthly_credits >= $cost) {
                $user->decrement('monthly_credits', $cost);
            } else {
                $remaining = $cost - $user->monthly_credits;

                $user->update([
                    'monthly_credits' => 0,
                    'topup_credits' => max(0, $user->topup_credits - $remaining),
                ]);
            }

            // 🧾 CREDIT TRANSACTION
            $transaction = CreditTransaction::create([
                'user_id' => $user->id,
                'amount' => -$cost,
                'type' => 'reveal_deduction',
                'description' => "Revealed {$type} for {$person->first_name} {$person->last_name}",
                'reference_id' => $person->id
            ]);

            // 🧾 REVEAL RECORD (protected by DB constraint anyway)
            RevealedContact::create([
                'user_id' => $user->id,
                'person_id' => $person->id,
                'type' => $type,
                'credit_transaction_id' => $transaction->id
            ]);

            // 📇 SYNC CONTACTS
            MyContact::updateOrCreate(
                [
                    'user_id' => $user->id,
                    'person_id' => $person->id
                ],
                [
                    'source' => 'reveal',
                    'is_revealed' => true,
                    'revealed_at' => now()
                ]
            );

            return response()->json(['value' => $value]);
        });
    }

    /**
     * USED BY PeopleController
     */
    public function checkRevealStatus($userId, array $personIds)
    {
        $reveals = RevealedContact::where('user_id', $userId)
            ->whereIn('person_id', $personIds)
            ->get()
            ->groupBy('person_id');

        $result = [];

        foreach ($personIds as $id) {
            $items = $reveals->get($id, collect());

            $result[$id] = [
                'email' => $items->contains('type', 'email'),
                'phone' => $items->contains('type', 'phone'),
            ];
        }

        return collect($result);
    }

    private function insufficientCreditsResponse($current, $required)
    {
        return response()->json([
            'message' => 'Insufficient credits.',
            'required' => $required,
            'current' => $current,
        ], 403);
    }
}