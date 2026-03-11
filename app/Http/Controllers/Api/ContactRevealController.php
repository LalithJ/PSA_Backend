<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\RevealedContact;
use App\Models\ContactDiscoveryJob;
use App\Models\Person; // Assuming your main table is 'people' and model is 'Person'
use Illuminate\Support\Facades\Auth;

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
    public function store(Request $request)
    {
        $request->validate([
            'person_id' => 'required|string',
            'type' => 'required|in:email,phone',
        ]);

        $userId = Auth::id();
        $personId = $request->person_id;
        $type = $request->type;

        // 1. Check if person exists in main DB and has the data
        $person = Person::find($personId);

        if (!$person) {
            return response()->json(['error' => 'Person not found'], 404);
        }

        $actualValue = $person->{$type};

        // SCENARIO A: Data exists in our DB
        if (!empty($actualValue)) {
            // Create the record if it doesn't exist (first-time reveal)
            RevealedContact::firstOrCreate([
                'user_id' => $userId,
                'person_id' => $personId,
                'type' => $type
            ]);

            return response()->json([
                'status' => 'revealed',
                'value' => $actualValue
            ]);
        }

        // SCENARIO B/C: Data is missing, trigger discovery job
        $job = ContactDiscoveryJob::firstOrCreate(
            [
                'person_id' => $personId,
                'type' => $type,
                'status' => 'pending'
            ],
            ['user_id' => $userId]
        );

        return response()->json([
            'status' => 'queued',
            'job_id' => $job->id,
            'message' => 'Discovery job started for ' . $type
        ]);
    }
}
