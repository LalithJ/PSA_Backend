<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Person;
use App\Models\SearchHistory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class PeopleController extends Controller
{
    public function search(Request $request): JsonResponse
    {
        $filters = $request->all();
        
        $query = Person::with(['experiences', 'education', 'socialProfiles']);

        // Apply filters
        if (!empty($filters['name'])) {
            $nameParts = explode(' ', $filters['name']);
            if (count($nameParts) >= 2) {
                $query->where(function($q) use ($nameParts) {
                    $q->where('first_name', 'LIKE', "%{$nameParts[0]}%")
                      ->orWhere('last_name', 'LIKE', "%{$nameParts[1]}%");
                });
            } else {
                $query->where(function($q) use ($filters) {
                    $q->where('first_name', 'LIKE', "%{$filters['name']}%")
                      ->orWhere('last_name', 'LIKE', "%{$filters['name']}%");
                });
            }
        }

        if (!empty($filters['company'])) {
            $query->where('company', 'LIKE', "%{$filters['company']}%");
        }

        if (!empty($filters['position'])) {
            $query->where('position', 'LIKE', "%{$filters['position']}%");
        }

        if (!empty($filters['location'])) {
            $query->where('location', 'LIKE', "%{$filters['location']}%");
        }

        if (!empty($filters['skills']) && is_array($filters['skills'])) {
            foreach ($filters['skills'] as $skill) {
                $query->whereJsonContains('skills', $skill);
            }
        }

        $results = $query->limit(100)->get()->map(function($person) use ($filters) {
            return $this->transformPersonToSearchResult($person, $filters);
        });

        // Save search history
        if ($request->user()) {
            SearchHistory::create([
                'id' => Str::uuid(),
                'user_id' => $request->user()->id,
                'query' => $filters['query'] ?? null,
                'filters' => $filters,
                'results_count' => $results->count()
            ]);
        }

        return response()->json($results->values());
    }

    public function show(string $id): JsonResponse
    {
        $person = Person::with(['experiences', 'education', 'socialProfiles'])->find($id);

        if (!$person) {
            return response()->json(['error' => 'Person not found'], 404);
        }

        return response()->json($this->transformPerson($person));
    }

    public function getSuggestedConnections(Request $request): JsonResponse
    {
        $limit = $request->get('limit', 3);
        $userId = $request->user()->id;

        // Get connected person IDs
        $connectedIds = \App\Models\Connection::where('user_id', $userId)
            ->pluck('person_id')
            ->toArray();

        // Get random suggestions excluding connected
        $suggestions = Person::whereNotIn('id', $connectedIds)
            ->inRandomOrder()
            ->limit($limit)
            ->get(['id', 'first_name', 'last_name', 'company', 'position', 'location', 'avatar_url', 'skills'])
            ->map(function($person) {
                return [
                    'id' => $person->id,
                    'firstName' => $person->first_name,
                    'lastName' => $person->last_name,
                    'company' => $person->company,
                    'position' => $person->position,
                    'location' => $person->location,
                    'avatar' => $person->avatar_url,
                    'skills' => $person->skills ?? [],
                    'lastUpdated' => $person->updated_at,
                ];
            });

        return response()->json($suggestions->values());
    }

    private function transformPersonToSearchResult($person, $filters): array
    {
        return [
            'id' => $person->id,
            'person' => $this->transformPerson($person),
            'relevanceScore' => $this->calculateRelevanceScore($person, $filters),
            'matchedFields' => $this->getMatchedFields($person, $filters),
        ];
    }

    private function transformPerson($person): array
    {
        return [
            'id' => $person->id,
            'firstName' => $person->first_name,
            'lastName' => $person->last_name,
            'email' => $person->email,
            'phone' => $person->phone,
            'company' => $person->company,
            'position' => $person->position,
            'location' => $person->location,
            'linkedinUrl' => $person->linkedin_url,
            'avatar' => $person->avatar_url,
            'bio' => $person->bio,
            'skills' => $person->skills ?? [],
            'experience' => $person->experiences->map(function($exp) {
                return [
                    'id' => $exp->id,
                    'company' => $exp->company,
                    'position' => $exp->position,
                    'startDate' => $exp->start_date,
                    'endDate' => $exp->end_date,
                    'description' => $exp->description,
                    'current' => $exp->current,
                ];
            })->toArray(),
            'education' => $person->education->map(function($edu) {
                return [
                    'id' => $edu->id,
                    'institution' => $edu->institution,
                    'degree' => $edu->degree,
                    'field' => $edu->field,
                    'startDate' => $edu->start_date,
                    'endDate' => $edu->end_date,
                    'gpa' => $edu->gpa,
                ];
            })->toArray(),
            'socialProfiles' => $person->socialProfiles->map(function($profile) {
                return [
                    'platform' => $profile->platform,
                    'url' => $profile->url,
                    'username' => $profile->username,
                ];
            })->toArray(),
            'lastUpdated' => $person->last_updated,
        ];
    }

    private function calculateRelevanceScore($person, $filters): int
    {
        $score = 50; // Base score

        if (!empty($filters['name'])) {
            $fullName = strtolower($person->first_name . ' ' . $person->last_name);
            if (str_contains($fullName, strtolower($filters['name']))) {
                $score += 20;
            }
        }

        if (!empty($filters['company']) && $person->company) {
            if (str_contains(strtolower($person->company), strtolower($filters['company']))) {
                $score += 15;
            }
        }

        if (!empty($filters['position']) && $person->position) {
            if (str_contains(strtolower($person->position), strtolower($filters['position']))) {
                $score += 15;
            }
        }

        if (!empty($filters['location']) && $person->location) {
            if (str_contains(strtolower($person->location), strtolower($filters['location']))) {
                $score += 10;
            }
        }

        if (!empty($filters['skills']) && $person->skills) {
            $matchingSkills = array_filter($person->skills, function($skill) use ($filters) {
                foreach ($filters['skills'] as $filterSkill) {
                    if (str_contains(strtolower($skill), strtolower($filterSkill))) {
                        return true;
                    }
                }
                return false;
            });
            $score += count($matchingSkills) * 5;
        }

        return min($score, 100);
    }

    private function getMatchedFields($person, $filters): array
    {
        $matched = [];

        if (!empty($filters['name']) && $person->first_name && $person->last_name) {
            $matched[] = 'name';
        }
        if (!empty($filters['company']) && $person->company) {
            $matched[] = 'company';
        }
        if (!empty($filters['position']) && $person->position) {
            $matched[] = 'position';
        }
        if (!empty($filters['location']) && $person->location) {
            $matched[] = 'location';
        }
        if (!empty($filters['skills']) && $person->skills && count($person->skills) > 0) {
            $matched[] = 'skills';
        }

        return $matched;
    }
}