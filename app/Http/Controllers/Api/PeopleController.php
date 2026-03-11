<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Person;
use App\Models\SearchHistory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use App\Http\Controllers\Api\ContactRevealController;

class PeopleController extends Controller
{
    /**
     * Handle the batch search request.
     */
    public function search(Request $request): JsonResponse
    {
        $filters = $request->all();
        $userId = $request->user()?->id;

        $query = Person::with(['experiences', 'education', 'socialProfiles']);

        // Filtering logic
        if (!empty($filters['name'])) {
            $query->where(function ($q) use ($filters) {
                $q->where('first_name', 'like', '%' . $filters['name'] . '%')
                    ->orWhere('last_name', 'like', '%' . $filters['name'] . '%');
            });
        }

        if (!empty($filters['company'])) {
            $query->where('company', 'like', '%' . $filters['company'] . '%');
        }

        $people = $query->limit(100)->get();

        // 1. Get Reveal Permissions for this user
        $revealStatus = collect();
        if ($userId) {
            $revealController = app(ContactRevealController::class);
            $revealStatus = $revealController->checkRevealStatus($userId, $people->pluck('id')->toArray());
        }

        // 2. Transform results and apply masking
        $results = $people->map(function ($person) use ($filters, $revealStatus) {
            $isRevealed = $revealStatus->get($person->id, ['email' => false, 'phone' => false]);
            return $this->transformPersonToSearchResult($person, $filters, $isRevealed);
        });

        // 3. Save search history
        if ($userId) {
            SearchHistory::create([
                'id' => Str::uuid(),
                'user_id' => $userId,
                'query' => $filters['name'] ?? null,
                'filters' => $filters,
                'results_count' => $results->count()
            ]);
        }

        return response()->json($results->values());
    }

    /**
     * Display a single person with masking applied.
     */
    public function show(Request $request, $id): JsonResponse
    {
        $person = Person::with(['experiences', 'education', 'socialProfiles'])->findOrFail($id);
        $userId = $request->user()?->id;

        $isRevealed = ['email' => false, 'phone' => false];
        if ($userId) {
            $revealController = app(ContactRevealController::class);
            $revealStatus = $revealController->checkRevealStatus($userId, [$id]);
            $isRevealed = $revealStatus->get($id, $isRevealed);
        }

        return response()->json($this->transformPersonToSearchResult($person, [], $isRevealed));
    }

    /**
     * PRIVATE HELPERS - DO NOT DELETE
     */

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
        return [
            'id' => $person->id,
            'firstName' => $person->first_name,
            'lastName' => $person->last_name,
            'email' => $isRevealed['email'] ? $person->email : $this->maskString($person->email),
            'phone' => $isRevealed['phone'] ? $person->phone : $this->maskString($person->phone),
            'company' => $person->company,
            'position' => $person->position,
            'location' => $person->location,
            'skills' => $person->skills,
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
        if (!empty($filters['name'])) $matched[] = 'name';
        if (!empty($filters['company'])) $matched[] = 'company';
        return $matched;
    }
}
