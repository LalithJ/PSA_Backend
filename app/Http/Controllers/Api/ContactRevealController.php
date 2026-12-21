<?php
 
namespace App\Http\Controllers\Api;
 
use App\Http\Controllers\Controller;
use App\Models\EmailScraperJob;
 use Illuminate\Http\Request;
 use App\Models\RevealedContact;
 use App\Models\MyContact;
 use App\Models\Person;
 use App\Models\CreditTransaction;
 use App\Models\User;
 use App\Services\ContactMessageContextBuilder;
use App\Services\CreditService;
 use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
 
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
 
         $totalCredits = $user->reveal_monthly_credits + $user->reveal_topup_credits;
 
         // If contact exists already in DB
         if ($this->hasContactValue($person, $type)) {
 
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

       return $this->processDiscovery($user->id, $person, $type, $cost);
     }
 
     /**
      * SAFE REVEAL LOGIC (CONCURRENCY SAFE)
      */
     /**
      * True when the person actually carries a revealable value. PHP's
      * !empty() treats the JSON-encoded empties ('[]', '""', 'null') and
      * whitespace as values, which charged a credit and returned '[]'.
      */
     private function hasContactValue(Person $person, string $type): bool
     {
         if ($type === 'email') {
             $emails = array_filter(
                 app(ContactMessageContextBuilder::class)->emailsFor($person),
                 fn ($e) => !in_array($e, ['""', 'null'], true),
             );

             return $emails !== [];
         }

         $value = trim((string) $person->{$type});

         // '0' is a placeholder (PHP's empty('0') was true in the old gate), so
         // it must stay a discovery trigger, not a charged reveal (F2).
         return $value !== '' && !in_array($value, ['0', '[]', '""', 'null'], true);
     }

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
                 return response()->json([
                     'status' => 'success',
                     'value' => $value,
                     'message' => 'Contact already revealed.',
                 ]);
             }
 
             // 💳 CHARGE CREDIT (concurrency-safe, shared logic) — same behaviour as before
             try {
                 $transaction = $this->creditService()->charge(
                     $user->id,
                     $cost,
                     'reveal_credit_deduction',
                     "Revealed {$type} for {$person->first_name} {$person->last_name}",
                     $person->id
                 );
             } catch (\RuntimeException $e) {
                 return response()->json([
                     'message' => 'Insufficient reveal credits. Please top up.',
                     'system' => 'reveal',
                     'required' => $cost,
                     'current' => $this->creditService()->availableCredits($user->id),
                 ], 403);
             }
 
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
 
             return response()->json([
    'status' => 'success',
    'value' => $value,
    'message' => 'Contact revealed successfully.'
]);
         });
     }
 
  /**
     * DISCOVERY FLOW LOGIC (CONCURRENCY SAFE SCRAPER INITIALIZATION)
      */
     private function processDiscovery($userId, $person, $type, $cost)
     {
        return DB::transaction(function () use ($userId, $person, $type, $cost) {

            // ✅ LOCK USER ROW
            $user = User::where('id', $userId)
                ->lockForUpdate()
                ->first();

            if (!$user) {
                return response()->json(['message' => 'User not found'], 404);
            }

            // 🔒 DUPLICATE JOB PREVENTION (Same user, same person, same type)
            $existingJob = \App\Models\EmailScraperJob::where('user_id', $user->id)
                ->where('match_type', $type)
                ->where('search_params->person_id', $person->id)
                ->whereIn('status', ['pending', 'processing'])
                ->first();

            if ($existingJob) {
                return response()->json([
                    'success' => true,
                    'type' => 'scraper_triggered',
                    'jobUuid' => $existingJob->job_uuid,
                    'message' => 'Job already in progress.'
                ], 202);
            }

            // 💳 CREDIT CHECK
            $availableCredits = $user->reveal_monthly_credits + $user->reveal_topup_credits;
 
             if ($availableCredits < $cost) {
                 return response()->json([
                     'message' => 'Insufficient reveal credits. Please top up.',
                     'system' => 'reveal',
                     'required' => $cost,
                     'current' => $availableCredits,
                 ], 403);
             }
 

 
             // 🚀 TRIGGER EMAIL/PHONE SCRAPER JOB
             $jobUuid = (string) Str::uuid();
 
             EmailScraperJob::create([
                 'user_id' => $user->id,
                 'job_uuid' => $jobUuid,
                 'status' => 'pending',
                 'progress' => 0,
                 'search_type' => 'contact_enrichment',
                 'match_type' => $type,
                 'search_params' => [
                     'person_id' => $person->id,
                     'first_name' => $person->first_name,
                     'last_name' => $person->last_name,
                     'target_type' => $type
                 ],
                 'started_at' => now(),
             ]);
 
             return response()->json([
                 'success' => true,
                 'type' => 'scraper_triggered',
                 'results' => null,
                 'jobUuid' => $jobUuid,
                 'message' => 'No local results found. Background search initiated.'
             ], 202);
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
             'message' => 'Insufficient reveal credits. Please top up.',
             'system' => 'reveal',
             'required' => $required,
             'current' => $current,
         ], 403);
     }

     private function creditService(): \App\Services\CreditService
     {
         return app(\App\Services\CreditService::class);
     }
 }