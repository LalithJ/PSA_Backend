<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Person;
use App\Models\SearchHistory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use App\Models\RevealedContact;
use App\Models\Lead;
use App\Models\ScraperJob;

class PeopleController extends Controller
{
    /**
     * The profile relations to eager-load + expose in the search/show response.
     * All scraped-from-Bright-Data child tables are loaded together so the
     * response shape stays consistent (single source of truth for the frontend).
     */
    private const WITH_RELATIONS = [
        'experiences',
        'education',
        'socialProfiles',
        'languages',
        'certifications',
        'projects',
        'publications',
        'volunteerExperience',
        'honorsAndAwards',
        'recommendations',
    ];

    public function search(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => 'nullable|string|max:255',
            'company' => 'nullable|string|max:255',
            'title' => 'nullable|string|max:255',
            'location' => 'nullable|string|max:255',
            'allowAdvanceSearch' => 'boolean'
        ]);

        // Normalize inputs
        $name = trim($validated['name'] ?? '');
        $company = trim($validated['company'] ?? '');
        $title = trim($validated['title'] ?? '');
        $location = trim($validated['location'] ?? '');

        // S2: wildcard-only filters (e.g. '%%%', '___') are not real search terms.
        // After stripping %/_/whitespace nothing remains -> reject before any
        // paid external SearchJob can be triggered.
        foreach (['name' => $name, 'company' => $company, 'title' => $title, 'location' => $location] as $value) {
            if ($value !== '' && trim(str_replace(['%', '_'], '', $value)) === '') {
                return response()->json([
                    'success' => false,
                    'type' => 'invalid_search',
                    'message' => 'Please enter a real search term (wildcards alone are not allowed).'
                ], 422);
            }
        }

        /**
         * 🚫 1. Block completely empty search
         */
        if ($name === '' && $company === '' && $title === '' && $location === '') {
            return response()->json([
                'success' => false,
                'type' => 'invalid_search',
                'message' => 'Please provide at least one search filter (name, company, title, or location).'
            ], 422);
        }

        /**
         * 🚫 2. Block ultra-broad queries
         * (no name + no company + weak title + weak location)
         */
        $isWeakTitle = mb_strlen($title) > 0 && mb_strlen($title) < 4;
        $isWeakLocation = mb_strlen($location) > 0
            && mb_strlen($location) < 3
            && ! $this->isKnownShortLocation($location);

        if (
            $name === '' &&
            $company === '' &&
            ($title === '' || $isWeakTitle) &&
            ($location === '' || $isWeakLocation)
        ) {
            return response()->json([
                'success' => false,
                'type' => 'invalid_search',
                'message' => 'Your search is too broad. Please add a more specific title, company, or location.'
            ], 422);
        }

        /**
         * ⚠️ 3. Special case: location-only must be meaningful
         */
        if ($name === '' && $company === '' && $title === '' && $location !== '') {
            if (mb_strlen($location) < 3 && ! $this->isKnownShortLocation($location)) {
                return response()->json([
                    'success' => false,
                    'type' => 'invalid_search',
                    'message' => 'Location is too short. Please enter a valid city, state, or country.'
                ], 422);
            }
        }

        $user = $request->user();
        $allowAdvanceSearch = $validated['allowAdvanceSearch'] ?? true;

        // SEARCH USAGE GATES (server-side; reject before any execution, consume nothing)
        // A search is allowed ONLY when BOTH the monthly AND daily allowances remain.
        $monthlyRemaining = $user?->remaining_searches ?? 0;
        $dailyRemaining = $user?->remaining_daily_searches ?? 0;

        if ($monthlyRemaining <= 0) {
            return response()->json([
                'success' => false,
                'code' => 'monthly_limit_reached',
                'message' => 'Your monthly search limit has been reached. Please try again next month.',
                'remaining' => 0,
                'remaining_daily' => $dailyRemaining,
            ], 429);
        }

        if ($dailyRemaining <= 0) {
            return response()->json([
                'success' => false,
                'code' => 'daily_limit_reached',
                'message' => 'Today\'s search limit has been reached. Please try again tomorrow.',
                'remaining' => $monthlyRemaining,
                'remaining_daily' => 0,
            ], 429);
        }

        $localResponse = $this->performLocalPersonSearch($validated, $user);

        if ($localResponse !== null) {
            return $localResponse;
        }

        if (! $allowAdvanceSearch) {
            return response()->json([
                'success' => true,
                'type' => 'no_results',
                'results' => [],
                'jobUuid' => null,
                'message' => 'No local results found and advanced search is disabled.'
            ]);
        }

        return $this->performAdvancedLeadSearch($validated, $user);
    }

    private function performLocalPersonSearch(array $validated, $user): ?JsonResponse
    {



        $query = Person::with(self::WITH_RELATIONS);
        // Filters
        if (!empty($validated['name'])) {
            // 1. Split the name into parts (e.g., ["Wasim", "Jabbar"])
            // No /u modifier: it makes preg_split() return false on invalid UTF-8
            // input, which then crashed the foreach below (F1). Splitting on
            // ASCII whitespace does not need Unicode mode.
            $nameParts = preg_split('/\s+/', trim($validated['name']), -1, PREG_SPLIT_NO_EMPTY);

            $query->where(function ($q) use ($nameParts) {
                foreach ($nameParts as $part) {
                    $pattern = '%' . $this->escapeLike($part) . '%';
                    // 2. Ensure each part of the search exists in either first or last name
                    $q->where(function ($inner) use ($pattern) {
                        $inner->whereRaw("first_name LIKE ? ESCAPE '!'", [$pattern])
                            ->orWhereRaw("last_name LIKE ? ESCAPE '!'", [$pattern]);
                    });
                }
            });
        }

        if (!empty($validated['company'])) {
            $query->whereRaw("company LIKE ? ESCAPE '!'", ['%' . $this->escapeLike($validated['company']) . '%']);
        }

        if (!empty($validated['title'])) {
            $titleTerms = preg_split('/[\s,;]+/', trim($validated['title']), -1, PREG_SPLIT_NO_EMPTY);

            foreach ($titleTerms as $titleTerm) {
                $titleTerm = trim($titleTerm, " \t\n\r\0\x0B,;");
                if ($titleTerm !== '') {
                    $query->whereRaw("position LIKE ? ESCAPE '!'", ['%' . $this->escapeLike($titleTerm) . '%']);
                }
            }
        }

        if (!empty($validated['location'])) {
            $searchLocation = $validated['location'];
            $query = $this->buildLocationQuery($query, $searchLocation);
        }

        // S6: deterministic order before the result cap.
        $people = $query->orderBy('id')->limit($this->maxResultsPerQuery($user))->get();
        if ($people->isEmpty()) {
            return null;
        }
        // Reveal status
        $revealStatus = $this->getRevealStatus(
            $user?->id,
            $people->pluck('id')->toArray()
        );

        // Transform results
        $results = $people->map(function ($person) use ($validated, $revealStatus) {
            $isRevealed = $revealStatus[$person->id] ?? [
                'email' => false,
                'phone' => false
            ];

            return $this->transformPersonToSearchResult(
                $person,
                $validated,
                $isRevealed
            );
        });

        // Search history
        if ($user) {
            SearchHistory::create([
                'user_id' => $user->id,
                'query' => $validated['name'] ?? null,
                'filters' => $validated,
                'results_count' => $results->count()
            ]);
        }

        // Refresh user
        $user?->refresh()->load('plan');

        return response()->json([
            'success' => true,
            'type' => 'local_search',
            'results' => $results->values(),
            'jobUuid' => null,
            'message' => 'Found in local database',
            'user' => $user,
            'meta' => [
                'total' => $results->count(),
                'remaining' => $user?->remaining_searches,
                'timestamp' => now()
            ]
        ]);
    }
    private function unifyResult($data, bool $isFromPeopleTable = true): array
    {
        // If it's a Person model, we might need to handle it differently than a Lead model
        if ($isFromPeopleTable) {
            return [
                'id' => $data->id,
                'person' => [
                    'id' => $data->id,
                    'firstName' => $data->first_name,
                    'lastName' => $data->last_name,
                    'email' => $data->email,
                    'phone' => $data->phone,
                    'company' => $data->company, // Ensure this matches your frontend expectation
                    'position' => $data->position,
                    'location' => $data->location,
                    'linkedinUrl' => $data->linkedin_url,
                    'avatar' => $data->avatar,
                    'bio' => $data->bio,
                    'skills' => $data->skills ?? [],
                    'experiences' => $data->experiences ?? [],
                    'education' => $data->education ?? [],
                ],
                'access_map' => ['email' => false, 'phone' => false], // You can update this based on reveal status
                'relevanceScore' => 50
            ];
        }

        // Logic for Lead conversion (Your "Advanced" logic)
        // ... insert your existing logic from performAdvancedLeadSearch here ...
    }
    private function performAdvancedLeadSearch(array $validated, $user): JsonResponse
    {
        // Search-Jobs (L5 replacement): on a genuine people-miss this creates (or
        // reuses+subscribes to) a top-level search_job and returns its public UUID.
        // The legacy lead-cache-as-results branch is REMOVED (leads are never
        // user-visible / decision gate per the frozen architecture), and we no
        // longer build scraper_jobs / return a scraper UUID from this method.

        $service = new \App\Services\SearchJobs\SearchJobService();
        $filters = [
            'name'     => $validated['name'] ?? null,
            'title'    => $validated['title'] ?? null,
            'company'  => $validated['company'] ?? null,
            'location' => $validated['location'] ?? null,
        ];

        $created = $service->findOrCreate($user, $filters);

        return response()->json([
            'success' => true,
            'type' => 'search_triggered',
            'results' => null,
            'searchJobUuid' => $created['jobUuid'],
            'jobUuid' => $created['jobUuid'],       // keep alias field so React's poll path still works during cutover
            'message' => $created['reused']
                ? ((in_array($created['status'] ?? null, [\App\Models\SearchJob::STATUS_PENDING, \App\Models\SearchJob::STATUS_RUNNING], true))
                    ? 'An identical search is already running; subscribed to it to avoid a duplicate.'
                    : 'An identical search already exists; reusing its results.')
                : 'No local results found. Background search initiated.',
        ], 202);
    }

    public function show(Request $request, $id): JsonResponse
    {
        $person = Person::with(self::WITH_RELATIONS)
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

    private function buildLocationQuery($query, string $searchLocation, string $column = 'location')
    {
        $normalized = mb_strtolower(trim($searchLocation));
        $stateAbbreviations = $this->getStateAbbreviations();

        $stateName = $stateAbbreviations[$normalized] ?? null;
        $normalizedCountry = $this->normalizeLocation($normalized);
        $countryName = ($normalizedCountry !== null && $normalizedCountry !== $normalized)
            ? $normalizedCountry
            : null;

        // A short code can be BOTH a US state and a country (in, de, ca, ...).
        // Match either interpretation instead of letting the state table win.
        $terms = array_values(array_unique(array_filter([$stateName, $countryName])));

        if (empty($terms)) {
            $terms = [$normalized];
        }

        $ukRegions = [];
        $isUnitedKingdom = in_array('united kingdom', $terms, true);

        if ($isUnitedKingdom) {
            $terms = array_merge($terms, [
                'uk',
                'gb',
                'gbr',
                'great britain',
                'britain',
            ]);
            $ukRegions = ['england', 'scotland', 'wales', 'northern ireland'];
        }

        // S3: US / USA / United States are symmetric aliases (like UK).
        $isUnitedStates = in_array('united states', $terms, true);

        if ($isUnitedStates) {
            $terms = array_merge($terms, ['us', 'usa', 'united states of america']);
        }

        // ISO-2 country_code match ONLY for the country interpretation (e.g. 'in'
        // -> Indiana OR India OR country_code='IN'); a US state name never maps
        // to a country code because normalizeLocation() leaves state names alone.
        $countryCodes = $this->countryCodesFor($normalizedCountry);

        $terms = array_unique(array_filter(array_map(
            static fn (string $term): string => mb_strtolower(trim($term)),
            $terms
        )));

        return $query->where(function ($locationQuery) use ($terms, $ukRegions, $isUnitedKingdom, $isUnitedStates, $countryCodes, $stateName, $column) {
            foreach ($terms as $term) {
                $this->whereLocationComponent($locationQuery, $column, $term);
            }

            if (! empty($countryCodes)) {
                $locationQuery->orWhereIn(\DB::raw('UPPER(country_code)'), $countryCodes);
            }

            foreach ($ukRegions as $region) {
                $locationQuery->orWhere(function ($regionQuery) use ($column, $region) {
                    $regionQuery
                        ->where(function ($componentQuery) use ($column, $region) {
                            $this->whereLocationComponent($componentQuery, $column, $region);
                        })
                        ->where(function ($countryQuery) {
                            $countryQuery
                                ->whereNull('country_code')
                                ->orWhereIn(\DB::raw('UPPER(country_code)'), ['GB', 'UK', 'GBR']);
                        });
                });
            }

            if ($stateName === null && $isUnitedKingdom) {
                $locationQuery->orWhereIn(\DB::raw('UPPER(country_code)'), ['GB', 'UK', 'GBR']);
            }
        });
    }

    /**
     * ISO-2/ISO-3 country codes for a canonical country name (country
     * interpretation only). Used for the UPPER(country_code) match in S3.
     */
    private function countryCodesFor(?string $countryName): array
    {
        if (! $countryName) {
            return [];
        }

        $map = [
            'united states' => ['US', 'USA'],
            'united kingdom' => ['GB', 'UK', 'GBR'],
            'canada' => ['CA'],
            'australia' => ['AU'],
            'sri lanka' => ['LK'],
            'india' => ['IN'],
            'germany' => ['DE'],
            'france' => ['FR'],
            'netherlands' => ['NL'],
            'united arab emirates' => ['AE'],
            'singapore' => ['SG'],
            'pakistan' => ['PK'],
            'bangladesh' => ['BD'],
            'thailand' => ['TH'],
            'nigeria' => ['NG'],
            'egypt' => ['EG'],
            'peru' => ['PE'],
            'chile' => ['CL'],
            'colombia' => ['CO'],
            'vietnam' => ['VN'],
            'greece' => ['GR'],
            'hungary' => ['HU'],
            'romania' => ['RO'],
            'ukraine' => ['UA'],
        ];

        return $map[$countryName] ?? [];
    }

    /**
     * Escape LIKE wildcards so user input cannot turn into '%' / '_' scans.
     * Pair with ESCAPE '!' in the SQL (same convention as whereLocationComponent).
     */
    private function escapeLike(string $term): string
    {
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term);
    }

    private function whereLocationComponent($query, string $column, string $term): void
    {
        $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term);
        $patterns = [
            $escaped,
            "{$escaped},%",
            "{$escaped}, %",
            "%,{$escaped},%",
            "%, {$escaped},%",
            "%,{$escaped}",
            "%, {$escaped}",
        ];

        $query->orWhere(function ($componentQuery) use ($column, $patterns) {
            foreach ($patterns as $pattern) {
                $componentQuery->orWhereRaw(
                    "LOWER({$column}) LIKE ? ESCAPE '!'",
                    [$pattern]
                );
            }
        });
    }

    private function isKnownShortLocation(string $location): bool
    {
        $normalized = mb_strtolower(trim($location));

        return isset($this->getStateAbbreviations()[$normalized])
            || $this->normalizeLocation($normalized) !== $normalized;
    }

    private function getStateAbbreviations(): array
    {
        return [
            'al' => 'Alabama',
            'ak' => 'Alaska',
            'az' => 'Arizona',
            'ar' => 'Arkansas',
            'ca' => 'California',
            'co' => 'Colorado',
            'ct' => 'Connecticut',
            'de' => 'Delaware',
            'fl' => 'Florida',
            'ga' => 'Georgia',
            'hi' => 'Hawaii',
            'id' => 'Idaho',
            'il' => 'Illinois',
            'in' => 'Indiana',
            'ia' => 'Iowa',
            'ks' => 'Kansas',
            'ky' => 'Kentucky',
            'la' => 'Louisiana',
            'me' => 'Maine',
            'md' => 'Maryland',
            'ma' => 'Massachusetts',
            'mi' => 'Michigan',
            'mn' => 'Minnesota',
            'ms' => 'Mississippi',
            'mo' => 'Missouri',
            'mt' => 'Montana',
            'ne' => 'Nebraska',
            'nv' => 'Nevada',
            'nh' => 'New Hampshire',
            'nj' => 'New Jersey',
            'nm' => 'New Mexico',
            'ny' => 'New York',
            'nc' => 'North Carolina',
            'nd' => 'North Dakota',
            'oh' => 'Ohio',
            'ok' => 'Oklahoma',
            'or' => 'Oregon',
            'pa' => 'Pennsylvania',
            'ri' => 'Rhode Island',
            'sc' => 'South Carolina',
            'sd' => 'South Dakota',
            'tn' => 'Tennessee',
            'tx' => 'Texas',
            'ut' => 'Utah',
            'vt' => 'Vermont',
            'va' => 'Virginia',
            'wa' => 'Washington',
            'wv' => 'West Virginia',
            'wi' => 'Wisconsin',
            'wy' => 'Wyoming',
            'dc' => 'District of Columbia',
        ];
    }

    private function normalizeLocation(?string $location): ?string
    {
        if (!$location) {
            return null;
        }

        $normalized = strtolower(trim($location));

        $aliases = [
            // United Kingdom
            'uk' => 'united kingdom',
            'gb' => 'united kingdom',
            'gbr' => 'united kingdom',
            'great britain' => 'united kingdom',
            'britain' => 'united kingdom',
            'united kingdom' => 'united kingdom',

            // Canada
            'ca' => 'canada',
            'canada' => 'canada',

            // Australia
            'au' => 'australia',
            'australia' => 'australia',

            // Sri Lanka
            'lk' => 'sri lanka',
            'sri lanka' => 'sri lanka',

            // India
            'in' => 'india',
            'india' => 'india',

            // Germany
            'de' => 'germany',
            'germany' => 'germany',

            // France
            'fr' => 'france',
            'france' => 'france',

            // Singapore
            'sg' => 'singapore',
            'singapore' => 'singapore',

            // United States
            'us' => 'united states',
            'usa' => 'united states',
            'united states' => 'united states',
            'united states of america' => 'united states',

            // Spain
            'es' => 'spain',
            'spain' => 'spain',

            // Italy
            'it' => 'italy',
            'italy' => 'italy',

            // Netherlands
            'nl' => 'netherlands',
            'netherlands' => 'netherlands',

            // Belgium
            'be' => 'belgium',
            'belgium' => 'belgium',

            // Switzerland
            'ch' => 'switzerland',
            'switzerland' => 'switzerland',

            // Sweden
            'se' => 'sweden',
            'sweden' => 'sweden',

            // Norway
            'no' => 'norway',
            'norway' => 'norway',

            // Denmark
            'dk' => 'denmark',
            'denmark' => 'denmark',

            // Finland
            'fi' => 'finland',
            'finland' => 'finland',

            // Ireland
            'ie' => 'ireland',
            'ireland' => 'ireland',

            // Portugal
            'pt' => 'portugal',
            'portugal' => 'portugal',

            // Poland
            'pl' => 'poland',
            'poland' => 'poland',

            // Czech Republic
            'cz' => 'czech republic',
            'czech republic' => 'czech republic',

            // Mexico
            'mx' => 'mexico',
            'mexico' => 'mexico',

            // Brazil
            'br' => 'brazil',
            'brazil' => 'brazil',

            // Argentina
            'ar' => 'argentina',
            'argentina' => 'argentina',

            // Japan
            'jp' => 'japan',
            'japan' => 'japan',

            // South Korea
            'kr' => 'south korea',
            'south korea' => 'south korea',

            // Malaysia
            'my' => 'malaysia',
            'malaysia' => 'malaysia',

            // New Zealand
            'nz' => 'new zealand',
            'new zealand' => 'new zealand',

            // South Africa
            'za' => 'south africa',
            'south africa' => 'south africa',

            // Taiwan
            'tw' => 'taiwan',
            'taiwan' => 'taiwan',

            // ========== ADDITIONAL MISSING COUNTRIES ==========
            // Austria
            'at' => 'austria',
            'austria' => 'austria',

            // China
            'cn' => 'china',
            'china' => 'china',

            // Hong Kong
            'hk' => 'hong kong',
            'hong kong' => 'hong kong',

            // Indonesia
            'id' => 'indonesia',
            'indonesia' => 'indonesia',

            // Israel
            'il' => 'israel',
            'israel' => 'israel',

            // Philippines
            'ph' => 'philippines',
            'philippines' => 'philippines',

            // Russia
            'ru' => 'russia',
            'russia' => 'russia',

            // Saudi Arabia
            'sa' => 'saudi arabia',
            'saudi arabia' => 'saudi arabia',

            // Turkey
            'tr' => 'turkey',
            'turkey' => 'turkey',

            // United Arab Emirates
            'ae' => 'united arab emirates',
            'uae' => 'united arab emirates',
            'united arab emirates' => 'united arab emirates',

            // Vietnam
            'vn' => 'vietnam',
            'vietnam' => 'vietnam',

            // Colombia
            'co' => 'colombia',
            'colombia' => 'colombia',

            // Chile
            'cl' => 'chile',
            'chile' => 'chile',

            // Peru
            'pe' => 'peru',
            'peru' => 'peru',

            // Egypt
            'eg' => 'egypt',
            'egypt' => 'egypt',

            // Nigeria
            'ng' => 'nigeria',
            'nigeria' => 'nigeria',

            // Greece
            'gr' => 'greece',
            'greece' => 'greece',

            // Hungary
            'hu' => 'hungary',
            'hungary' => 'hungary',

            // Romania
            'ro' => 'romania',
            'romania' => 'romania',

            // Ukraine
            'ua' => 'ukraine',
            'ukraine' => 'ukraine',

            // Pakistan
            'pk' => 'pakistan',
            'pakistan' => 'pakistan',

            // Bangladesh
            'bd' => 'bangladesh',
            'bangladesh' => 'bangladesh',

            // Thailand
            'th' => 'thailand',
            'thailand' => 'thailand',
        ];
        return $aliases[$normalized] ?? $location;
    }

    private function transformPersonToSearchResult($person, $validated, $isRevealed)
    {
        return [
            'id' => $person->id,
            'person' => [
                'id' => $person->id,
                'firstName' => $person->first_name,
                'lastName' => $person->last_name,
                // Only show the value if it's been revealed
                'email' => $isRevealed['email'] ? $person->email : null,
                'phone' => $isRevealed['phone'] ? $person->phone : null,
                'company' => $person->company, // Use 'company', not 'organization_name'
                'position' => $person->position,
                'location' => $person->location,
                'linkedinUrl' => $person->linkedin_url,
                'avatar' => $person->avatar_url,
                'bio' => $person->bio,
                'skills' => $person->skills ?? [],
                'experiences' => $person->experiences, // Make sure this is loaded
                'education' => $person->education,
                'socialProfiles' => $person->socialProfiles,
                // Scraped scalar profile stats (camelCase, consistent with above).
                'countryCode' => $person->country_code,
                'connections' => $person->connections,
                'followers' => $person->followers,
                'influencer' => (bool) $person->influencer,
                // Scraped rich profile data (child tables; relations pass through
                // their DB columns like experiences/education for a single topology).
                'languages' => $person->languages,
                'certifications' => $person->certifications,
                'projects' => $person->projects,
                'publications' => $person->publications,
                'volunteerExperience' => $person->volunteerExperience,
                'honorsAndAwards' => $person->honorsAndAwards,
                'recommendations' => $person->recommendations,
            ],
            'access_map' => [
                'email' => (bool)$isRevealed['email'],
                'phone' => (bool)$isRevealed['phone'],
            ],
            'relevanceScore' => 50, // Or your calculation logic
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

    /**
     * GET /api/my-contacts
     * List the authenticated user's saved contacts (from my_contacts, populated
     * when a contact is revealed), with person details + reveal status.
     */
    public function myContacts(Request $request): JsonResponse
    {
        $user = $request->user();

        $contacts = $user->myContacts()
            ->with('person')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(500)
            ->get();

        // Per-type reveal status (email vs phone) for all these person ids.
        $personIds = $contacts->pluck('person_id')->all();
        $revealMap = app(ContactRevealController::class)->checkRevealStatus($user->id, $personIds);

        $results = $contacts->map(function ($mc) use ($revealMap) {
            $person = $mc->person;
            $reveal = $revealMap->get($mc->person_id, ['email' => false, 'phone' => false]);

            return [
                'id' => $mc->id,
                'person_id' => $mc->person_id,
                'source' => $mc->source,
                'is_revealed' => $mc->is_revealed,
                'revealed' => [
                    'email' => (bool) ($reveal['email'] ?? false),
                    'phone' => (bool) ($reveal['phone'] ?? false),
                ],
                'revealed_at' => $mc->revealed_at?->toISOString(),
                'created_at' => $mc->created_at?->toISOString(),
                'person' => $person ? [
                    'id' => $person->id,
                    'first_name' => $person->first_name,
                    'last_name' => $person->last_name,
                    'name' => trim(($person->first_name ?? '') . ' ' . ($person->last_name ?? '')),
                    // Per-type reveal gate: never expose the raw value unless
                    // that contact type was actually revealed by this user.
                    'email' => ($reveal['email'] ?? false) ? $person->email : null,
                    'phone' => ($reveal['phone'] ?? false) ? $person->phone : null,
                    'company' => $person->company,
                    'position' => $person->position,
                    'location' => $person->location,
                    'avatar_url' => $person->avatar_url,
                    'linkedin_url' => $person->linkedin_url,
                ] : null,
            ];
        })->values();

        return response()->json([
            'contacts' => $results,
        ]);
    }

    /**
     * Canonicalize a single search filter for dedup comparison and storage.
     *
     * Case-insensitive + whitespace-normalized: trims leading/trailing space,
     * collapses runs of internal whitespace to a single space, then lowercases.
     *
     * null (absent) -> null. A value that normalizes to an empty string
     * (e.g. present-but-empty) -> null, so empty and absent are deliberately
     * equivalent for dedup semantics (the worker treats both as an unapplied
     * filter, producing the same Serper query).
     */
    private function normalizeSearchFilter(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = preg_replace('/\s+/', ' ', trim($value));

        return $value === '' ? null : mb_strtolower($value);
    }

    /**
     * Resolve the max results-per-query cap for a search from the authenticated
     * user's CURRENT subscription plan (source of truth). Never trusts the
     * frontend. Falls back to a sensible default if no plan/limit is available.
     */
    private function maxResultsPerQuery($user): int
    {
        $limit = optional($user?->plan)->max_results_per_query;

        return is_int($limit) && $limit > 0 ? $limit : 30;
    }
}
