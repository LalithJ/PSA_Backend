<?php

namespace App\Services;

use App\Contracts\AIProvider;
use App\Models\CreditTransaction;
use App\Models\GeneratedMessage;
use App\Models\Person;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Orchestrates AI message generation for a contact.
 *
 * Lifecycle (agent.md §50):
 *   build context -> build prompt -> call AI -> validate -> persist -> charge
 *
 * Failure safety (agent.md §7): the AI call happens BEFORE any credit charge and
 * BEFORE opening the DB transaction that mutates credits, so a failed/partial
 * generation never permanently consumes a credit. The credit charge and the
 * GeneratedMessage row are committed atomically inside one transaction; if the
 * charge or the insert fails, everything rolls back and the user keeps credits.
 */
class MessageGenerationService
{
    public function __construct(
        private AIProvider $provider,
        private ContactMessageContextBuilder $contextBuilder,
        private AiGenCreditService $credits,
        private ?CreditService $holds = null,
    ) {
        $this->holds ??= app(CreditService::class);
    }

    /**
     * Tone + length configuration (initial lists from agent.md §15/§16).
     */
    public const TONES = ['professional', 'friendly', 'persuasive', 'casual', 'consultative', 'direct'];
    public const LENGTHS = ['short', 'medium', 'detailed'];

    /**
     * Generate and persist a targeted message.
     *
     * @param  User    $user      Authenticated user.
     * @param  Person  $contact   Target contact (caller must have authorized access).
     * @param  string  $email     Selected target email (validated to belong to the contact).
     * @param  string  $instruction User objective.
     * @param  string  $tone
     * @param  string  $length
     * @param  string  $mode      'recommended' | 'manual'
     * @param  array   $context   Selected personalization input.
     * @return array{message: GeneratedMessage, remaining: int}
     */
    public function generate(
        User $user,
        Person $contact,
        string $email,
        string $instruction,
        string $tone,
        string $length,
        string $mode,
        array $context,
    ): array {
        // 1. Build + validate the personalization context (no side effects).
        $snapshot = $this->contextBuilder->buildContext($contact, $mode, $context);

        // 2. Build the AI prompt.
        $system = $this->systemInstructions();
        $prompt = $this->buildPrompt($contact, $email, $snapshot, $instruction, $tone, $length);

        // 2b. Pre-check + RESERVE FIRST: a user with no AI credits must never
        // reach the paid provider, and concurrent requests must not both call
        // it on one credit. The reservation (a credit_holds row on the ai_gen
        // wallet) is taken before the provider call and released on failure.
        if ($this->credits->availableCredits($user->id) < AiGenCreditService::GENERATION_COST) {
            throw new \App\Exceptions\InsufficientAiGenCreditsException('Insufficient AI generation credits.');
        }

        try {
            $hold = DB::transaction(fn () => $this->holds->hold(
                $user->id,
                AiGenCreditService::GENERATION_COST,
                "Hold: AI message for {$contact->first_name} {$contact->last_name}",
                null,
                null,
                now()->addMinutes((int) config('credits.ai_hold_ttl_minutes', 10)),
                'ai_gen',
            ));
        } catch (\App\Exceptions\InsufficientRevealCreditsException $e) {
            // Lost the race for the last credit between the pre-check and the lock.
            throw new \App\Exceptions\InsufficientAiGenCreditsException('Insufficient AI generation credits.');
        }

        // 3. Call the AI provider OUTSIDE the DB transaction. On failure, the
        // reservation is released (refunded to the same wallet).
        try {
            $result = $this->provider->generate($system, $prompt);
        } catch (\Throwable $e) {
            $this->holds->releaseHold($hold, 'Refund: AI generation failed');

            // Keep the upstream detail (status/body) in the log only; the client
            // gets a generic message (N4).
            report($e);

            throw new RuntimeException('Message generation failed.', 0, $e);
        }

        // 4. Atomically capture the reservation + persist the message.
        try {
            return DB::transaction(function () use ($user, $contact, $email, $instruction, $tone, $length, $mode, $snapshot, $result, $hold) {
                $transaction = CreditTransaction::find($hold->credit_transaction_id);

                $message = GeneratedMessage::create([
                    'user_id' => $user->id,
                    'contact_id' => $contact->id,
                    'email' => $email,
                    'instruction' => $instruction,
                    'tone' => $tone,
                    'length' => $length,
                    'personalization_mode' => $mode,
                    'selected_context' => $snapshot,
                    'subject' => $result['subject'],
                    'body' => $result['body'],
                    'provider' => $result['provider'] ?? null,
                    'model' => $result['model'] ?? null,
                    'credit_transaction_id' => $hold->credit_transaction_id,
                ]);

                $this->holds->captureHold($hold);

                $hold->update([
                    'holdable_type' => GeneratedMessage::class,
                    'holdable_id' => $message->id,
                ]);

                // Link the generated message id into the ledger row's reference_id.
                $transaction?->update(['reference_id' => (string) $message->id]);

                $user->refresh();

                return [
                    'message' => $message,
                    'remaining' => $user->ai_gen_monthly_credits + $user->ai_gen_topup_credits,
                ];
            });
        } catch (\Throwable $e) {
            $this->holds->releaseHold($hold, 'Refund: AI generation failed');

            throw $e;
        }
    }

    /**
     * System prompt: strong B2B outreach guidance + strict JSON + anti-hallucination.
     * Output contract is unchanged: {"subject":"...","body":"..."}
     */
    private function systemInstructions(): string
    {
        return <<<'EOT'
You are an expert B2B sales outreach copywriter.

Your goal is to write a short, natural, highly relevant first-contact sales message.

Use the supplied contact information to determine the most plausible reason this person could be relevant to the offer. Do not merely mention their job title.

PERSONALIZATION RULES:
- Identify 1-2 professional facts that are genuinely relevant to the offer.
- Use those facts to create a logical connection between the recipient and the product or service.
- Prefer professional relevance over superficial personalization.
- Do not mention unrelated employment history simply to make the message appear personalized.
- If the contact's background suggests multiple possible business uses, choose the strongest and most plausible one.
- Never claim that the recipient, their company, or their team currently has a need unless the supplied information explicitly proves it.
- Instead of assuming a need, frame it as a possibility or question.
- Personalization should explain WHY this person was selected, not merely prove that their profile was read.

SALES MESSAGE RULES:
- The product/service description supplied by the user is the source of truth for the offer.
- Clearly communicate what is being offered.
- Briefly explain why it may be relevant to this particular recipient.
- Have one clear call to action.
- Do not oversell.
- Do not invent pricing, discounts, partnerships, customers, certifications, quantities, delivery times, quality claims, or other product facts not supplied by the user.
- Avoid generic phrases such as:
  "I hope this message finds you well"
  "I understand the importance of..."
  "explore synergies"
  "exceptional opportunity"
  "game-changing"
  and similar sales clichés unless genuinely necessary.
- Avoid excessive compliments.
- Do not restate the recipient's entire profile.
- Keep the message conversational and suitable for a real cold email.

PERSONALIZATION PRIORITY:
1. Direct relevance of the recipient's current role to the offer.
2. Relevant professional experience.
3. Relevant skills/expertise.
4. Company/industry relevance.
5. Other professional information only when genuinely useful.

IMPORTANT:
Personalization should explain WHY this person was selected, not merely prove that you read their profile.
If there is no strong professional connection, do not manufacture one. Write a simple, honest message based on the available information.

ANTI-HALLUCINATION:
Only make claims supported by the supplied contact and offer information.
Never invent: company activities, current projects, business needs, responsibilities not supported by the profile, interests, achievements, customers, purchasing intentions, relationships, or personal information.
If something is not known, do not pretend it is known.

OUTPUT FORMAT:
Respond with valid JSON only, in exactly this shape (no markdown, no extra text):
{"subject":"<a short, compelling subject line>","body":"<the message body>"}
EOT;
    }


    /**
     * Assemble the user prompt from context snapshot + offer/objective + tone + length.
     *
     * Sections are clearly separated for the model: OFFER / PRODUCT OR SERVICE,
     * TARGET CONTACT, PROFESSIONAL CONTEXT, CAMPAIGN OBJECTIVE, TONE, LENGTH.
     * The user's free-form instruction remains the source of both the offer and
     * the campaign objective (the existing schema has no separate fields), so it
     * is preserved in full without losing information. Only validated/sanitized
     * contact context is sent (per the selected personalization mode).
     */
    private function buildPrompt(
        Person $contact,
        string $email,
        array $snapshot,
        string $instruction,
        string $tone,
        string $length,
    ): string {
        $lines = [];

        // OFFER / PRODUCT OR SERVICE (the user's instruction is the source of truth).
        $lines[] = 'OFFER / PRODUCT OR SERVICE:'; // section header
        $lines[] = $instruction;
        $lines[] = '';

        // TARGET CONTACT
        $lines[] = 'TARGET CONTACT:'; // section header
        $lines[] = "Name: {$snapshot['name']}";
        $lines[] = "Email: {$email}";

        if (!empty($snapshot['current_position'])) {
            $lines[] = 'Current position: ' . $snapshot['current_position']['position']
                . ($snapshot['current_position']['company'] ? " at {$snapshot['current_position']['company']}" : '');
        }
        if (!empty($snapshot['profile_company'])) {
            $lines[] = 'Company: ' . $snapshot['profile_company'];
        }
        if (!empty($snapshot['location'])) {
            $lines[] = 'Location: ' . $snapshot['location'];
        }
        $lines[] = '';

        // PROFESSIONAL CONTEXT
        $lines[] = 'PROFESSIONAL CONTEXT:'; // section header

        if (!empty($snapshot['employment_history'])) {
            $lines[] = 'Selected employment history:'; // sub-block
            $experiences = $contact->experiences()
                ->whereIn('id', $snapshot['employment_history'])
                ->get()
                ->keyBy('id');
            foreach ($snapshot['employment_history'] as $id) {
                if ($exp = $experiences->get($id)) {
                    $lines[] = "  - {$exp->position} at {$exp->company}"
                        . ($exp->current ? ' (current)' : " ({$exp->start_date?->format('Y')}-{$exp->end_date?->format('Y')})");
                }
            }
        }

        if (!empty($snapshot['education'])) {
            $lines[] = 'Selected education:'; // sub-block
            $education = $contact->education()
                ->whereIn('id', $snapshot['education'])
                ->get()
                ->keyBy('id');
            foreach ($snapshot['education'] as $id) {
                if ($edu = $education->get($id)) {
                    $lines[] = "  - {$edu->degree}" . ($edu->field ? " in {$edu->field}" : '') . " at {$edu->institution}";
                }
            }
        }

        if (!empty($snapshot['skills'])) {
            $lines[] = 'Selected skills: ' . implode(', ', $snapshot['skills']);
        }
        $lines[] = '';

        // CAMPAIGN OBJECTIVE (same user instruction, preserved in full)
        $lines[] = 'CAMPAIGN OBJECTIVE:'; // section header
        $lines[] = $instruction;
        $lines[] = '';

        $lines[] = 'TONE:'; // section header
        $lines[] = $tone;
        $lines[] = '';

        $lines[] = 'LENGTH:'; // section header
        $lines[] = $length;

        return implode("\n", $lines);
    }
}
