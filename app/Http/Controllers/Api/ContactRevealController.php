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
    public function store(Request $request): \Illuminate\Http\JsonResponse
    {
        $request->validate([
            'person_id' => 'required|string|exists:people,id',
            'type' => 'required|in:email,phone',
        ]);

        /** @var \App\Models\User $user */
        $user = $request->user();
        $personId = $request->person_id;
        $type = $request->type;
        $cost = 1; // Define the credit cost for a reveal

        // 1. Check if the person and the requested data field exist and are not empty
        $person = Person::find($personId);
        $contact_value = $person->{$type};

        if (empty($contact_value)) {
            return response()->json(['message' => 'Contact data not available for this person.'], 404);
        }

        // 2. Check if the user has already revealed this specific contact info
        $alreadyRevealed = $user->revealedContacts()
            ->where('person_id', $personId)
            ->where('type', $type)
            ->exists();

        if ($alreadyRevealed) {
            return response()->json([
                'message' => 'Contact detail already revealed.',
                'data' => [$type => $contact_value]
            ]);
        }

        // 3. Check if the user has enough credits
        if ($user->credits < $cost) {
            return response()->json([
                'message' => 'Insufficient credits.',
                'required_credits' => $cost,
                'current_credits' => $user->credits,
            ], 403); // 403 Forbidden
        }

        // 4. Use a database transaction to perform the unlock
        // This ensures that we only deduct credits if the reveal record is created successfully.
        try {
            DB::transaction(function () use ($user, $personId, $type, $cost) {
                // Decrement user credits
                $user->decrement('credits', $cost);

                // Create the record in the revealed_contacts table
                $user->revealedContacts()->create([
                    'person_id' => $personId,
                    'type' => $type,
                ]);
            });
        } catch (\Exception $e) {
            // Log the exception for debugging
            report($e);
            return response()->json(['message' => 'An error occurred while revealing the contact.'], 500);
        }

        // 5. Success: Return the "clean" contact data
        return response()->json(['data' => [$type => $contact_value]]);
    }
}
