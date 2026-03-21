<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\RevealedContact;
use App\Models\Person;
use Illuminate\Support\Facades\DB;

class ContactRevealController extends Controller
{
    /**
     * Check reveal status for a list of IDs.
     * Used internally by PeopleSearchController.
     */
    public function checkRevealStatus($userId, array $personIds)
    {
        return RevealedContact::where('user_id', $userId)
            ->whereIn('person_id', $personIds)
            ->get()
            ->groupBy('person_id')
            ->map(function ($items) {
                return [
                    'email' => $items->contains('type', 'email'),
                    'phone' => $items->contains('type', 'phone'),
                ];
            });
    }

    /**
     * POST handler for the REVEAL button.
     */
    public function store(Request $request, $personId): \Illuminate\Http\JsonResponse
    {
        $request->validate(['type' => 'required|in:email,phone']);
        $user = $request->user();
        $type = $request->type;
        $person = Person::findOrFail($personId);

        $contact_value = $person->{$type};
        $cost = 1;

        // 1. HANDLE EXISTING DATA (Instant Path)
        if (!empty($contact_value)) {
            // If it's already "Not Found", it's free. If it's an email, it's paid.
            $actualCost = ($contact_value === 'Not Found') ? 0 : $cost;
            return $this->processReveal($user, $person, $type, $actualCost, $contact_value);
        }

        // 2. HANDLE EMPTY DATA (Discovery Path)
        // IMPORTANT: Check credits BEFORE triggering the job
        if ($user->credits < $cost) {
            return response()->json([
                'message' => 'Insufficient credits to start discovery.',
                'required_credits' => $cost,
                'current_credits' => $user->credits,
            ], 403);
        }

        // 3. TRIGGER DISCOVERY
        // Since we verified credits, we can now safely dispatch the job
        // DiscoveryJob::dispatch($person->id, $type, $user->id);

        return response()->json([
            'status' => 'processing',
            'message' => 'Credits verified. Discovery in progress...'
        ], 202);
    }

    /**
     * Helper to handle the actual DB transaction for reveals
     */
    private function processReveal($user, $person, $type, $cost, $value)
    {
        // Check if already revealed by this specific user
        $alreadyRevealed = $user->revealedContacts()
            ->where('person_id', $person->id)
            ->where('type', $type)
            ->exists();

        if ($alreadyRevealed) {
            return response()->json(['value' => $value]);
        }

        try {
            DB::transaction(function () use ($user, $person, $type, $cost) {
                if ($cost > 0) {
                    $user->decrement('credits', $cost);
                }
                $user->revealedContacts()->create([
                    'person_id' => $person->id,
                    'type' => $type,
                ]);
            });
            $user->refresh();
            return response()->json(['value' => $value]);
        } catch (\Exception $e) {
            return response()->json(['message' => 'Transaction failed'], 500);
        }
    }
}
