<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Person;
use App\Models\SearchHistory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use App\Models\RevealedContact;

class PeopleController extends Controller
{
    public function search(Request $request): JsonResponse
    {
        $filters = $request->all();
        $user = $request->user();

        $query = Person::with(['experiences', 'education', 'socialProfiles']);

        // 🔍 Filters
        if (!empty($filters['name'])) {
            $query->where(function ($q) use ($filters) {
                $q->where('first_name', 'like', "%{$filters['name']}%")
                    ->orWhere('last_name', 'like', "%{$filters['name']}%");
            });
        }

        if (!empty($filters['company'])) {
            $query->where('company', 'like', "%{$filters['company']}%");
        }

        $people = $query->limit(100)->get();

        // 🔐 reveal status (DIRECT QUERY — no controller dependency)
        $revealStatus = $this->getRevealStatus(
            $user?->id,
            $people->pluck('id')->toArray()
        );

        // 🎯 transform results
        $results = $people->map(function ($person) use ($filters, $revealStatus) {

            $isRevealed = $revealStatus[$person->id] ?? [
                'email' => false,
                'phone' => false
            ];

            return $this->transformPersonToSearchResult(
                $person,
                $filters,
                $isRevealed
            );
        });

        // 🧾 search history
        if ($user) {
            SearchHistory::create([
                'user_id' => $user->id,
                'query' => $filters['name'] ?? null,
                'filters' => $filters,
                'results_count' => $results->count()
            ]);
        }

        // 🔄 REFRESH: Force Laravel to recalculate 'remaining_searches' 
        // after the new history row has been added to the DB.
        $user->refresh()->load('plan');
        return response()->json([
            'results' => $results->values(),
            'user' => $user ? $user->load('plan') : null, // Include refreshed user state
            'meta' => [
                'total' => $results->count(),
                'remaining' => $user->remaining_searches,
                'timestamp' => now()
            ]
        ]);
    }

    public function show(Request $request, $id): JsonResponse
    {
        $person = Person::with(['experiences', 'education', 'socialProfiles'])
            ->findOrFail($id);

        $user = $request->user();

        $revealStatus = $this->getRevealStatus(
            $user?->id,
            [$id]
        );

        $isRevealed = $revealStatus[$id] ?? [
            'email' => false,
            'phone' => false
        ];

        return response()->json(
            $this->transformPersonToSearchResult($person, [], $isRevealed)
        );
    }

    /**
     * 🔐 CENTRALIZED REVEAL STATUS CHECK
     */
    private function getRevealStatus($userId, array $personIds): array
    {
        if (!$userId || empty($personIds)) {
            return [];
        }

        $rows = RevealedContact::where('user_id', $userId)
            ->whereIn('person_id', $personIds)
            ->get();

        $result = [];

        foreach ($personIds as $id) {
            $items = $rows->where('person_id', $id);

            $result[$id] = [
                'email' => $items->contains('type', 'email'),
                'phone' => $items->contains('type', 'phone'),
            ];
        }

        return $result;
    }

    private function transformPersonToSearchResult($person, $filters, $isRevealed): array
    {
        return [
            'id' => $person->id,
            'person' => $this->transformPerson($person, $isRevealed),
            'access_map' => $isRevealed,
            'relevanceScore' => $this->calculateRelevanceScore($person, $filters),
            'matchedFields' => $this->getMatchedFields($person, $filters),
        ];
    }

    private function transformPerson($person, $isRevealed): array
    {
        $rawEmail = (string) ($person->email ?? '');
        $rawPhone = (string) ($person->phone ?? '');

        return [
            'id' => $person->id,
            'firstName' => $person->first_name,
            'lastName' => $person->last_name,

            'email' => $isRevealed['email']
                ? $rawEmail
                : ($rawEmail ? $this->maskString($rawEmail) : null),

            'phone' => $isRevealed['phone']
                ? $rawPhone
                : ($rawPhone ? '+1 ****' : null),

            'company' => $person->company,
            'position' => $person->position,
            'location' => $person->location,
            'avatar' => $person->avatar_url,
            'linkedinUrl' => $person->linkedin_url,
            'bio' => $person->bio,

            'skills' => is_array($person->skills)
                ? $person->skills
                : json_decode($person->skills ?? '[]', true),

            'experiences' => $person->experiences,
            'education' => $person->education,
            'socialProfiles' => $person->socialProfiles,
        ];
    }

    private function maskString($string)
    {
        if (!$string) return null;

        if (str_contains($string, '@')) {
            $parts = explode('@', $string);
            return substr($parts[0], 0, 1) . '***@' . $parts[1];
        }

        return substr($string, 0, 3) . '****';
    }

    private function calculateRelevanceScore($person, $filters): int
    {
        $score = 50;

        if (!empty($filters['name'])) {
            $fullName = strtolower($person->first_name . ' ' . $person->last_name);

            if (str_contains($fullName, strtolower($filters['name']))) {
                $score += 30;
            }
        }

        return min($score, 100);
    }

    private function getMatchedFields($person, $filters): array
    {
        $matched = [];

        if (!empty($filters['name'])) {
            $matched[] = 'name';
        }

        if (!empty($filters['company'])) {
            $matched[] = 'company';
        }

        return $matched;
    }

    public function checkEmailStatus($id)
    {
        $person = Person::where('id', $id)
            ->where('email_status', 'verified')
            ->first();

        if (!$person) {
            return response()->json(['status' => 'pending'], 202);
        }

        return response()->json([
            'status' => 'completed',
            'email' => $person->email
        ]);
    }
}
