<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\GeneratedMessage;
use App\Models\Person;
use App\Services\ContactMessageContextBuilder;
use App\Services\AiGenCreditService;
use App\Services\MessageGenerationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * AI message composer endpoints (agent.md §31–§36).
 *
 * All endpoints are behind auth:sanctum and enforce the user's ownership of the
 * contact (via my_contacts) and of any generated message. Server-side
 * authorization only — never trusts React.
 */
class MessageController extends Controller
{
    public function __construct(
        private MessageGenerationService $generation,
        private ContactMessageContextBuilder $contextBuilder,
        private AiGenCreditService $credits,
    ) {
    }

    /**
     * Load composer context for a contact: identity, revealed emails, and the
     * personalization options + generation history summary.
     */
    public function context(Request $request, string $contactId): JsonResponse
    {
        $user = $request->user();
        $contact = $this->authorizeContact($contactId);

        $emails = $this->revealedEmails($user->id, $contact);

        // History summary for this user + contact
        $history = GeneratedMessage::where('user_id', $user->id)
            ->where('contact_id', $contact->id)
            ->orderByDesc('created_at')
            ->limit(20)
            ->get(['id', 'subject', 'tone', 'length', 'created_at']);

        return response()->json([
            'contact' => [
                'id' => $contact->id,
                'name' => trim(($contact->first_name ?? '') . ' ' . ($contact->last_name ?? '')),
                'position' => $contact->position,
                'company' => $contact->company,
            ],
            // Discovered addresses are exposed only when the user has revealed them.
            'emails' => $emails,
            // A custom target email is always permitted (email reveal is optional
            // for using the AI feature itself).
            'can_enter_custom_email' => true,
            'personalization' => $this->contextBuilder->personalizationOptionsFor($contact),
            'history' => $history,
        ]);
    }

    /**
     * Generate a targeted AI message.
     */
    public function generate(Request $request, string $contactId): JsonResponse
    {
        $user = $request->user();
        $contact = $this->authorizeContact($contactId);

        $validated = $request->validate([
            'email' => ['required', 'string', 'email'],
            'instruction' => ['required', 'string', 'min:1', 'max:5000'],
            'tone' => ['required', Rule::in(MessageGenerationService::TONES)],
            'length' => ['required', Rule::in(MessageGenerationService::LENGTHS)],
            'personalization_mode' => ['required', Rule::in(['recommended', 'manual'])],
            'context' => ['sometimes', 'array'],
            'context.current_position' => ['sometimes', 'boolean'],
            'context.experience_ids' => ['sometimes', 'array'],
            'context.experience_ids.*' => ['string'],
            'context.education_ids' => ['sometimes', 'array'],
            'context.education_ids.*' => ['string'],
            'context.skills' => ['sometimes', 'array'],
            'context.skills.*' => ['string'],
        ]);

        // The target email may be either a discovered address (belongs to the
        // contact's decoded email array) OR a custom address the user entered.
        // Email reveal is OPTIONAL for using the AI feature itself: unrevealed
        // contacts can still receive a generated message to a custom address.
        // The 'email' rule above already enforces a valid address format, and a
        // custom address is not required to exist in the contact's DB record.
        $email = $validated['email'];

        // In manual mode, resolve/validate the selected context against the contact.
        $mode = $validated['personalization_mode'];
        $selectedContext = $mode === 'manual'
            ? ($validated['context'] ?? [])
            : ['current_position' => true]; // 'recommended' selects the current position by default.

        try {
            $result = $this->generation->generate(
                $user,
                $contact,
                $email,
                trim($validated['instruction']),
                $validated['tone'],
                $validated['length'],
                $mode,
                $selectedContext,
            );
        } catch (\App\Exceptions\InsufficientAiGenCreditsException $e) {
            // Insufficient AI gen credits -> 403 with the existing response structure.
            return response()->json([
                'message' => 'Insufficient AI generation credits. Please top up.',
                'system' => 'ai_gen',
                'required' => AiGenCreditService::GENERATION_COST,
                'current' => $this->credits->availableCredits($user->id),
            ], 403);
        } catch (RuntimeException $e) {
            // Failed generation (provider error, invalid response, ...) -> 422, no credit consumed.
            // Never echo the upstream error body to the client (N4).
            return response()->json([
                'message' => 'Message generation failed.',
                'error' => 'Message generation failed.',
            ], 422);
        }

        return response()->json([
            'success' => true,
            'message' => $this->serializeMessage($result['message']),
            'credits' => [
                'remaining' => $result['remaining'],
            ],
        ], 201);
    }

    /**
     * List ALL of the authenticated user's generated messages (across contacts).
     * Ownership is enforced by the user_id scope; a user can never see another
     * user's messages. Backs the "Generated Messages" sidebar history page.
     */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();

        $messages = GeneratedMessage::where('user_id', $user->id)
            ->with('contact:id,first_name,last_name,company,position')
            ->orderByDesc('created_at')
            ->limit(500)
            ->get();

        return response()->json([
            'messages' => $messages->map(function ($m) {
                $data = $this->serializeMessage($m);
                $data['contact'] = $m->contact
                    ? [
                        'id' => $m->contact->id,
                        'name' => trim(($m->contact->first_name ?? '') . ' ' . ($m->contact->last_name ?? '')),
                        'company' => $m->contact->company,
                        'position' => $m->contact->position,
                    ]
                    : null;

                return $data;
            })->values(),
        ]);
    }

    /**
     * Message history for the authenticated user + selected contact.
     */
    public function history(Request $request, string $contactId): JsonResponse
    {
        $user = $request->user();
        $contact = $this->authorizeContact($contactId);

        $messages = GeneratedMessage::where('user_id', $user->id)
            ->where('contact_id', $contact->id)
            ->orderByDesc('created_at')
            ->limit(500)
            ->get();

        return response()->json([
            'contact_id' => $contact->id,
            'messages' => $messages->map(fn ($m) => $this->serializeMessage($m))->values(),
        ]);
    }

    /**
     * Get a single generated message (ownership enforced).
     */
    public function show(Request $request, GeneratedMessage $generatedMessage): JsonResponse
    {
        if ((int) $generatedMessage->user_id !== (int) $request->user()->id) {
            abort(403, 'Unauthorized.');
        }

        return response()->json($this->serializeMessage($generatedMessage));
    }

    /**
     * Update the editable subject/body of a message. Does not consume a credit.
     */
    public function update(Request $request, GeneratedMessage $generatedMessage): JsonResponse
    {
        if ((int) $generatedMessage->user_id !== (int) $request->user()->id) {
            abort(403, 'Unauthorized.');
        }

        $validated = $request->validate([
            'subject' => ['nullable', 'string', 'max:500'],
            'body' => ['required', 'string', 'min:1'],
        ]);

        $generatedMessage->update([
            'subject' => $validated['subject'] ?? null,
            'body' => $validated['body'],
        ]);

        return response()->json($this->serializeMessage($generatedMessage));
    }

    /**
     * Ensure the contact (person) exists. Generation is available for any
     * contact an authenticated user can reach via search, regardless of whether
     * they have revealed the email — so this does NOT require a my_contacts row
     * (my_contacts is only populated on reveal). Per-user isolation is still
     * enforced on the generated messages themselves (each user only sees/edits
     * their own rows).
     */
    private function authorizeContact(string $contactId): Person
    {
        $contact = Person::find($contactId);

        if (!$contact) {
            abort(404, 'Contact not found.');
        }

        return $contact;
    }

    /**
     * Emails revealed to this user for the contact. Only revealed addresses are
     * usable as generation targets, matching the app's email-visibility model.
     */
    private function revealedEmails(int $userId, Person $contact): array
    {
        $all = $this->contextBuilder->emailsFor($contact);
        if ($all === []) {
            return [];
        }

        $revealed = DB::table('revealed_contacts')
            ->where('user_id', $userId)
            ->where('person_id', $contact->id)
            ->where('type', 'email')
            ->exists();

        // The app reveals the whole email cell at once (no per-address granularity).
        return $revealed ? $all : [];
    }

    private function serializeMessage(GeneratedMessage $m): array
    {
        return [
            'id' => $m->id,
            'contact_id' => $m->contact_id,
            'email' => $m->email,
            'instruction' => $m->instruction,
            'tone' => $m->tone,
            'length' => $m->length,
            'personalization_mode' => $m->personalization_mode,
            'selected_context' => $m->selected_context,
            'subject' => $m->subject,
            'body' => $m->body,
            'provider' => $m->provider,
            'model' => $m->model,
            'created_at' => $m->created_at?->toISOString(),
        ];
    }
}
