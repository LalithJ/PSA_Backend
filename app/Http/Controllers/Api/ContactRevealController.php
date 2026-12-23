<?php
 
namespace App\Http\Controllers\Api;
 
use App\Http\Controllers\Controller;
use App\Models\CreditHold;
use App\Models\EmailScraperJob;
 use Illuminate\Http\Request;
 use App\Models\RevealedContact;
 use App\Models\MyContact;
 use App\Models\Person;
 use App\Models\CreditTransaction;
 use App\Models\User;
 use App\Services\ContactMessageContextBuilder;
 use App\Services\ContactRevealService;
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

        // R4/R5: no credit pre-check here. A zero-credit user must still be able
        // to (a) re-read an already-revealed contact, (b) capture an active hold
        // after discovery completes, and (c) retry discovery and get the existing
        // in-flight jobUuid (202). Every credit check lives inside
        // processReveal()/processDiscovery(), AFTER the alreadyRevealed, hold and
        // existing-job checks under the user row lock.

        // If contact exists already in DB
        if ($this->hasContactValue($person, $type)) {
            return $this->processReveal($user->id, $person, $type, $cost, $contactValue);
        }

        // No data yet -> discovery flow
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
         return $this->revealService()->hasContactValue($person, $type);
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
                 // A hold may still be open for this person/type (e.g. a second
                 // job completed after the reveal): refund it, never keep it.
                 $staleHold = $this->activeHold($user->id, $person, $type);
                 if ($staleHold) {
                     $this->creditService()->releaseHold($staleHold, "Refund: {$type} already revealed for {$person->first_name} {$person->last_name}");
                 }

                 return response()->json([
                     'status' => 'success',
                     'value' => $value,
                     'message' => 'Contact already revealed.',
                 ]);
             }

             // Two-phase reveal: if the background enrichment already reserved
             // a credit for this person/type, CAPTURE it instead of charging
             // again (the reservation is the payment).
             $hold = $this->activeHold($user->id, $person, $type);

             if ($hold) {
                 $this->creditService()->captureHold($hold);
                 $transaction = CreditTransaction::find($hold->credit_transaction_id);

                 $this->revealService()->createRevealRecords(
                     $user->id,
                     $person,
                     $type,
                     $transaction?->id,
                 );

                 return response()->json([
                     'status' => 'success',
                     'value' => $value,
                     'message' => 'Contact revealed successfully.'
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
             $this->revealService()->createRevealRecords($user->id, $person, $type, $transaction->id);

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
        try {
        return DB::transaction(function () use ($userId, $person, $type, $cost) {

            // ✅ LOCK USER ROW
            $user = User::where('id', $userId)
                ->lockForUpdate()
                ->first();

            if (!$user) {
                return response()->json(['message' => 'User not found'], 404);
            }

            // 🔒 DUPLICATE JOB PREVENTION (Same user, same person, same type)
            // Person-level dedup: at most ONE open email_scraper_jobs row per
            // (person_id, type), shared across users. Lock the person row so
            // concurrent discoveries for the same person serialise (the user
            // lock is held first, then the person lock).
            Person::where('id', $person->id)->lockForUpdate()->first();

            $openJob = EmailScraperJob::where('match_type', $type)
                ->where('search_params->person_id', $person->id)
                ->whereIn('status', ['pending', 'processing'])
                ->lockForUpdate()
                ->first();

            // This user already holds a credit on the open job -> idempotent 202.
            if ($openJob) {
                $ownHold = CreditHold::where('user_id', $user->id)
                    ->where('wallet', 'reveal')
                    ->where('status', CreditHold::STATUS_HELD)
                    ->where('holdable_type', EmailScraperJob::class)
                    ->where('holdable_id', $openJob->id)
                    ->first();

                if ($ownHold) {
                    return response()->json([
                        'success' => true,
                        'type' => 'scraper_triggered',
                        'jobUuid' => $openJob->job_uuid,
                        'message' => 'Job already in progress.'
                    ], 202);
                }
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
             if ($openJob) {
                 // Another user's job is already running for this person/type:
                 // reuse it and reserve THIS user's own credit on it.
                 $job = $openJob;
                 $jobUuid = $job->job_uuid;
             } else {
             $jobUuid = (string) Str::uuid();

             $job = EmailScraperJob::create([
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
             ]);
             }

             // 💳 RESERVE ONE CREDIT NOW (hold -> capture on found, release on
             // fail/timeout). Without this a user with 1 credit could trigger
             // unlimited background enrichments. The hold lives on the job so
             // the server can finalize/refund it without the browser.
             $this->creditService()->hold(
                 $user->id,
                 $cost,
                 "Hold: {$type} reveal for {$person->first_name} {$person->last_name}",
                 $jobUuid,
                 $job,
                 now()->addMinutes((int) config('credits.reveal_hold_ttl_minutes', 15)),
             );

             return response()->json([
                 'success' => true,
                 'type' => 'scraper_triggered',
                 'results' => null,
                 'jobUuid' => $jobUuid,
                 'message' => 'No local results found. Background search initiated.'
             ], 202);
         });
        } catch (\App\Exceptions\InsufficientRevealCreditsException $e) {
            // U9: only the insufficient-credits condition maps to 403; any other
            // RuntimeException (e.g. a misconfigured hold) propagates as a 500.
            return $this->insufficientCreditsResponse(
                $this->creditService()->availableCredits($userId),
                $cost,
            );
        }
     }

     /**
      * The open (held) reservation for this user + person + type, if any.
      */
     private function activeHold(int $userId, Person $person, string $type): ?\App\Models\CreditHold
     {
         $jobIds = EmailScraperJob::where('match_type', $type)
             ->where('search_params->person_id', $person->id)
             ->pluck('id');

         if ($jobIds->isEmpty()) {
             return null;
         }

         return \App\Models\CreditHold::where('user_id', $userId)
             ->where('wallet', 'reveal')
             ->where('status', \App\Models\CreditHold::STATUS_HELD)
             ->where('holdable_type', EmailScraperJob::class)
             ->whereIn('holdable_id', $jobIds)
             ->orderByDesc('id')
             ->lockForUpdate()
             ->first();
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

     private function revealService(): ContactRevealService
     {
         return app(ContactRevealService::class);
     }
 }
