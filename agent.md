Special note: All following tasks are completed. This is for reference purpose so we have an anchor point where we left. 
Project Dir : M:\Projects\Laravel\PSA\PSA_Updated_Version\psb

DECISION (2026-12-23): Stripe = top-ups only. Main plans = JVZoo only. Do not re-add Stripe subscriptions. See docs/DECISIONS.md.

FROZEN ANCHOR (2026-08-11, refrozen 2026-09-01):
State is a verified baseline. Dual credit wallets (reveal + AI-gen) + Stripe-ready

PROVIDER SPLIT (2026-09-23, step 7a — SUPERSEDES the OurScraper-direct integration on the
user search-job path): Laravel has ONE provider client, `PythonProviderServiceClient`, to the
standalone Python provider service (psa_api_layer) which owns provider order/fallback + all
vendor I/O. Laravel sends only `criteria`; the service resolves its configured order.
`OurScraperProvider` is retired from the execution path (kept for rollback only) and becomes
the Python-side `own_provider` adapter to psascraper (disabled until 7c). See
`docs/provider-service-integration.md` (authoritative for 7a). No Laravel-side provider chain,
manager, or api-order map.
top-up system + DB-driven plans (Starter/Pro/Enterprise) + My Contacts feature + AI
message feature are all complete. Newest: server-side search entitlements —
monthly_searches (monthly_search_limit), daily_search_limit (200/800/2400, UTC startOfDay reset),
max_results_per_query (30/50/70). Search accounting (one SearchHistory row per executed
local-result search) and daily/monthly gates (429, daily_limit_reached /
monthly_limit_reached, consume nothing) are implemented + tested. Only the local-result
path charges; the advanced/lead-cache path is unchanged. Backend suite: 81 tests /
337 assertions passing (73/299 refrozen 2026-08-17; +8/38 dedup added 2026-09-01).
Newest (2026-09-01): advanced-search scraper-job DEDUP normalization — case-insensitive +
whitespace-normalized matching of name/title/company/location (see "DEDUP" section below).
Docs below are the authoritative spec; frozen features must not
go stale — update this anchor when the baseline changes.

FROZEN BASELINE — DO NOT reinterpret existing architecture.
Before changing search accounting, scraper jobs, credits, or billing, inspect and trace
the complete existing execution path, including the external Python scraper. Do not assume
that functionality must exist inside Laravel simply because Laravel exposes the related API.
The Python scraper is responsible for scraper execution and job completion/failure status.
Search consumption occurs only through the existing successful local-result accounting path
described in §2.1.

FROZEN — ADVANCED-SEARCH SCRAPER-JOB DEDUP NORMALIZATION (2026-09-01, verified live).
`PeopleController::performAdvancedLeadSearch()` reuses an in-flight `scraper_jobs` row when a
pending/processing job is EQUIVALENT to the current request (case-insensitive +
whitespace-normalized), so identical/whitespace/case-equivalent queries from ANY user do not
re-submit the same Bright Data scrape. Cross-user equivalent queries subscribe the non-owner via
`ScraperJobSubscriber` (reuse job_uuid, no duplicate job).
- Canonicalizer `normalizeSearchFilter(?string): ?string`, applied once to name/title/company/
  location before BOTH the dedup `<=>` compare AND `ScraperJob::create` storage:
    null -> null; preg_replace('/\s+/',' ',trim()); value==='' ? null : mb_strtolower().
  Empty (present-but-empty) is deliberately equivalent to absent (null): the worker treats both
  as an unapplied filter -> same Serper query. NULL-safe (<=>) so absent filters compare equal.
- Collation-INDEPENDENT by design: PHP lowercases both sides; does NOT rely on the
  `scraper_jobs` utf8mb4_unicode_ci collation (future collation change cannot break dedup).
- Rule: only `pending`/`processing` jobs are matched (completed/failed are never reused); a new
  job is created when any parameter's presence or value differs (that changes the Serper query
  -> different results). Case-only / whitespace-only variations dedup (Serp ignores case/spacing).
- `people` table untouched; subscriber logic, search accounting, reveal, plans, billing unchanged.
- Tests: tests/Feature/ScraperJobDedupTest.php = 8 tests / 38 assertions PASS.
  Verification: single-user repeat + trailing-space dedup; cross-user -> 3 subscriber rows / 0 new
  jobs; worker processed all 5 distinct jobs -> completed/100, 204 leads, NO duplicate jobs.
  (Broader suite still has PRE-EXISTING schema-isolation failures in other feature test classes,
  unrelated to dedup; documented separately.)

FROZEN — "ASYNC" TERMINOLOGY (DO NOT CONFUSE REMOTE JOB ASYNC WITH LOCAL
PYTHON CONCURRENCY).

In this project, Bright Data's enrichment operation is asynchronous at the
REMOTE JOB level, not necessarily asynchronous at the Python worker execution/
thread level.

The intended lifecycle is:
  1. Python submits the batch to Bright Data.
  2. Python may synchronously wait for the HTTP submission response. The response
     may take a significant amount of time (for example, ~90 seconds or longer),
     depending on Bright Data/network behavior.
  3. When Bright Data returns the async acknowledgement/snapshot_id, Python
     persists that snapshot_id in: leads.enrichment_snapshot_id and transitions
     the leads to: enrichment_submitted.
  4. The submission cycle ends.
  5. A later worker cycle reads the persisted snapshot_id from the DB and polls
     Bright Data.
  6. If the remote job is not ready, the worker leaves the durable state unchanged
     and ends that cycle.
  7. When the remote job is ready, a later cycle downloads and processes it.

Conceptually:
  SUBMIT -> wait for HTTP acknowledgement -> snapshot_id -> persist DB state -> END
  LATER CYCLE -> read snapshot_id -> poll remote job -> not ready -> END
  LATER CYCLE -> poll -> ready -> download/process

The word "async" here refers primarily to the lifecycle of the remote Bright
Data job after submission.

DO NOT interpret "async" as a requirement to introduce: Python asyncio,
coroutines, threads, futures, callbacks, background HTTP threads, or Java-style
concurrent execution — unless a separate, explicit performance/concurrency
requirement is introduced and approved. The scraper is intentionally designed
around a simple worker loop, durable DB state, and state-dependent routing.

Laravel is decoupled from the scraper. Laravel does not need to know about the
scraper's execution/thread model. It reads the durable state from the database.
The DB is the durable bridge between scraper cycles and Laravel.

KEY DISTINCTION:
  REMOTE ASYNC JOB: Bright Data continues processing independently after
    snapshot_id is issued.
  LOCAL EXECUTION: The Python worker may remain synchronously blocked while
    waiting for the initial HTTP response that contains snapshot_id. That is
    acceptable and does NOT violate the async design.

Do not redesign this architecture merely because the Bright Data API is
described as "async." Follow the existing plan and preserve this separation.

AI-Powered Targeted Message Generation — Source of Truth

Version: 1.0
Status: Implementation Specification
Application: Existing B2B SaaS
Backend: Laravel
Frontend: React + Vite
Feature: AI-generated targeted B2B messages

1. Objective

Add an AI-powered message-generation feature to the existing B2B contact application.

A user can:

Select a contact.
Open the AI message composer.
Select the email address they want to target.
Select which contact information should be used for personalization.
Enter an objective/instruction.
Select message tone and length.
Generate a targeted message.
Review and edit the generated message.
Regenerate/refine it if desired. (Refinement actions are FUTURE / PLANNED — see §22.)
Copy the message or open the user's local email client with the message populated.
Access previously generated messages for the contact.

The feature must integrate with the application's existing plans, credit system, top-up system, authentication, contacts, and expenditure tracking.

The existing application must not be rebuilt.

2. Existing Usage Model

The application has two independent consumption systems.

2.1 Search entitlements (THREE independent server-side limits)

Search usage is controlled by three INDEPENDENT plan entitlements, all enforced
server-side (never trust the frontend):

    subscription_plans.monthly_search_limit        = monthly_searches   (commercial monthly allowance)
    subscription_plans.daily_search_limit      = daily_search_limit      (server-side anti-abuse/search-volume cap)
    subscription_plans.max_results_per_query = max people returned by one search

    monthly_searches   -> maximum SEARCH OPERATIONS during the billing month (customer's commercial allowance)
    daily_search_limit     -> maximum SEARCH OPERATIONS during one calendar day (internal anti-abuse cap)
    max_results_per_query -> maximum PEOPLE returned by ONE search operation

Current plan configuration:

    Plan        Monthly   Daily   Max results/query
    Starter     1,000     200     30
    Pro         10,000    800     50
    Enterprise  50,000    2,400   70

Rules — SEARCH OPERATION definition:
- ONE successful search request = ONE search operation, regardless of how many
  people it returns (0, 4, 30, 50, or 70). Returning 30 people does NOT consume 30 searches.
- max_results_per_query does NOT change the count of searches consumed.

Rules — AUTHORIZATION:
- Allow a search ONLY when BOTH are true (daily AND monthly must both have remaining):
      daily searches remaining > 0
      AND
      monthly searches remaining > 0
- If a search is REJECTED because a limit was already reached, NOTHING is deducted
  (no monthly search, no daily search, no credit).

Rules — daily_search_limit is NOT a credit/wallet:
- It is NOT a second credit wallet.
- It is NOT a purchasable resource.
- It is NOT deducted from reveal credits (reveal_monthly_credits / reveal_topup_credits).
- It is NOT deducted from AI-generation credits (ai_gen_monthly_credits / ai_gen_topup_credits).
- It is only a cap on the NUMBER OF SEARCH OPERATIONS per calendar day.
- DO NOT create search_wallet / daily_search_credits / search_topup_credits /
  search_credit_service. Extend the EXISTING SearchHistory-based usage tracking
  (the same mechanism used for the monthly allowance), not a parallel credit system.

Rules — USAGE TRACKING (extends the existing mechanism; only the LOCAL result path matters):
- SearchHistory is the single usage ledger. A search is RECORDED (charged) exactly
  where the existing code records a successful local-result search — the
  SearchHistory::create call in PeopleController::performLocalPersonSearch().
  The post-scraper re-run (React calls performSearch with advanced disabled, which
  re-queries the people table and hits the local path) is what triggers that charge.
- The advanced / lead-cache path is UNCHANGED (it is not a charge point; do not add
  accounting there).
- monthly usage = count of SearchHistory rows where created_at >= now()->startOfMonth()
- daily usage   = count of SearchHistory rows where created_at >= now()->startOfDay()
- timezone: the application's established convention is UTC (config('app.timezone')).
  Both period counts use the app's UTC clock. Daily usage resets automatically at
  each UTC calendar-day boundary (startOfDay); no manual admin reset and no new
  timezone rule is introduced.
- The existing index (user_id, created_at) supports both counts.

Rules — ERROR / UI BEHAVIOR (enforced on /api/people/search):
- Monthly allowance exhausted -> HTTP 429, code 'monthly_limit_reached', message:
  "Your monthly search limit has been reached. Please try again next month."
  (and the response still carries the remaining search counts.)
- Daily cap reached -> HTTP 429, code 'daily_limit_reached', message:
  "Today's search limit has been reached. Please try again tomorrow."
- Both rejections happen BEFORE any search execution and consume nothing.
- daily_search_limit is mainly an internal anti-abuse control; it need not be
  advertised as a headline pricing feature (not required on the public pricing page).
- max_results_per_query is orthogonal: it caps people returned per search but does
  not affect search consumption.

The existing search mechanism and SearchHistory remain the usage-tracking backbone;
this entitlement only adds the daily cap alongside the existing monthly allowance and
the max_results_per_query cap.

2.2 Credit wallets (TWO independent systems)

The application has two independent credit wallets, both recorded in the shared
credit_transactions ledger and distinguished by type.

Reveal credit wallet (contact reveal / export)

    users.reveal_monthly_credits + users.reveal_topup_credits

    Deduction order:
        reveal_monthly_credits
            ↓
        reveal_topup_credits

AI generation credit wallet (AI message generation / refinement)

    users.ai_gen_monthly_credits + users.ai_gen_topup_credits

    Deduction order:
        ai_gen_monthly_credits
            ↓
        ai_gen_topup_credits

The two wallets are fully separate: consuming one never touches the other.
Each has its own default monthly allowance from the plan and its own top-up pool.

3. New Credit Expenditure

AI message generation becomes the application's third credit-consuming operation.

Existing transaction types (REVEAL system):

monthly
topup
reveal_credit_deduction
refund

New AI-gen system types:

ai_gen_monthly_credit
ai_gen_topup_credit
ai_gen_credit_deduction
ai_gen_credit_refund

Final transaction types (shared credit_transactions ledger, distinguished by type):

monthly
topup
reveal_credit_deduction
refund
ai_gen_monthly_credit
ai_gen_topup_credit
ai_gen_credit_deduction
ai_gen_credit_refund

Generation cost

One successful AI message generation = 1 credit (AiGenCreditService::GENERATION_COST).

The cost must not be hard-coded throughout the application.

Define it in one appropriate location, for example a feature/service constant or configuration value:

AI message generation cost = 1 credit

This allows the cost to be changed later without modifying multiple controllers.

4. Credit Consumption Rules

AI generation consumes the AI-GEN wallet, not the reveal wallet.

Before generation:

Calculate available AI-gen credits
        ↓
ai_gen_monthly_credits + ai_gen_topup_credits
        ↓
Verify >= 1

If insufficient:

HTTP 403

with the application's existing insufficient-credit response structure where appropriate.

The response should provide:

{
    "message": "Insufficient AI generation credits. Please top up.",
    "system": "ai_gen",
    "required": 1,
    "current": 0
}

Reveal actions use the same 403 shape with:

{
    "message": "Insufficient reveal credits. Please top up.",
    "system": "reveal",
    "required": 1,
    "current": 0
}

The `system` field ('reveal' | 'ai_gen') lets the frontend route the user to the
correct top-up. Do not create a separate credit error transport — the two systems
share the same response structure and the same 403 semantics.

5. Credit Deduction

A successful generation must produce:

amount = -1
type = ai_gen_credit_deduction

Example:

CreditTransaction

user_id: X
amount: -1
type: ai_gen_credit_deduction
description: Generated AI message for John Smith
reference_id: generated_message_id

This deduction is charged against the AI-GEN wallet (ai_gen_monthly_credits first,
then ai_gen_topup_credits) by AiGenCreditService. The reveal wallet is untouched.
The generated message should be linked to its credit transaction.

6. Credit Safety / Concurrency

Credit deduction must be concurrency safe.

The implementation must prevent:

Negative balances
Double spending
Two simultaneous requests spending the same credit
A generation consuming more than one credit accidentally

The existing contact-reveal approach uses:

DB::transaction(...)
User::lockForUpdate()

The new generation expenditure must use an equivalent safe mechanism.

If the existing codebase contains a reusable credit-consumption service, use it.

If not, the implementation may extract the common deduction logic from the existing reveal implementation into a reusable service without changing its existing behavior.

Do not perform a broad credit-system rewrite as part of this feature.

7. Failed Generation

A failed AI generation must not permanently consume a credit.

The implementation must ensure that a user is charged only when the generation succeeds.

Examples of failures:

AI provider failure
Timeout
Invalid provider response
Internal generation exception
Unable to construct valid generated message

The exact transaction strategy may reserve/check the credit before generation, but any failed generation must leave the user's usable credit balance unchanged.

8. Contact Selection

The feature starts from an existing contact.

Example:

Contact list
    ↓
John Smith
    ↓
Generate Message

The composer must load the relevant contact information from the existing contact/person system.

Do not duplicate contact information into the frontend database.

9. Multiple Email Addresses

A contact may have multiple email addresses.

The composer must provide an email-selection interface.

Example:

Target Email

○ john@company.com
○ john.smith@company.com
○ john.personal@gmail.com

Exactly one email should be selected as the target destination for a generated message.

The selected email must be stored with the generated message.

The email selected for sending is independent from the personalization information selected for AI generation.

10. Personalization Context

The AI must not automatically receive the entire raw contact record.

Instead, Laravel must construct a deliberate AI context.

Conceptually:

Contact
   ↓
ContactMessageContextBuilder
   ↓
Selected/relevant contact information
   ↓
AI prompt

The context may contain:

Contact name
Current position
Company
Selected previous positions
Selected skills
Education
Location
Other supported professional information

Only information selected/recommended for personalization should be passed to the AI.

11. Personalization Modes

The UI must support two modes.

AI Recommended

Default mode.

The system determines which available contact information is most relevant to the user's objective.

Example:

AI Recommended

✓ Current Marketing Director position
✓ Digital Marketing
✓ Previous FMCG experience

[Customize]
Manual

The user explicitly selects information.

Example:

Employment History

☑ Marketing Director
  Acme Ltd
  2022 – Present

☑ Senior Marketing Manager
  XYZ Corporation
  2019 – 2022

☐ Marketing Executive
  ABC Ltd
  2016 – 2019

Skills:

Skills

☑ Digital Marketing
☑ SEO
☐ Social Media
☑ Lead Generation

The user should be able to select individual employment records and individual skills.

12. Personalization Preview

Before generation, the interface should allow the user to understand what information is being used.

Example:

Personalization

John Smith
Marketing Director — Acme Ltd

Current position
Marketing Director

Selected skills
Digital Marketing
SEO
Lead Generation

Previous experience
Senior Marketing Manager — XYZ Corporation

This builds trust and prevents unexpected personalization.

13. Context Snapshot

The generated message must retain the personalization context used at generation time.

This is important because contact information may change later.

For example:

August 9
John = Marketing Director

Later:

September
John = VP Marketing

The historical message should still represent the context used when it was originally generated.

The implementation should therefore store an appropriate context snapshot with the generated message.

JSON is appropriate for this snapshot.

14. User Instruction

The composer must provide a free-form instruction field.

Example:

Create a message introducing our soap products and ask
if they would be interested in wholesale distribution.

The instruction is the user's objective, not the complete AI prompt.

React must not construct the system prompt.

15. Tone

Initial tone options:

Professional
Friendly
Persuasive
Casual
Consultative
Direct

The exact final list may be kept configurable.

Default:

Professional
16. Length

Initial options:

Short
Medium
Detailed

Default:

Short

B2B outreach should favor concise messaging.

17. AI Prompt Architecture

React sends the user's instruction and generation settings to Laravel.

Laravel constructs the AI request.

Conceptually:

SYSTEM INSTRUCTIONS
        +
CONTACT CONTEXT
        +
USER OBJECTIVE
        +
TONE
        +
LENGTH
        ↓
AI Provider

React must not be responsible for constructing the final AI prompt.

18. Anti-Hallucination Rule

The AI must not fabricate contact information.

The system prompt must explicitly instruct the AI:

Only make factual claims about the contact, company, experience, skills, or other personal/professional attributes that are supported by the supplied context.

The AI must not invent:

Employment
Skills
Achievements
Company facts
Interests
Recent activities
Personal information
19. AI Provider Abstraction

The application should not tightly couple the feature to one AI provider.

Conceptually:

MessageGenerationService
          ↓
       AIProvider
          ↓
 ┌────────┼─────────┐
 │        │         │
OpenAI  DeepSeek   Other

The actual provider implementation can be selected through configuration.

The rest of the application should interact with a common generation interface.

20. Generated Output

The AI response must contain:

Subject
Body

Example:

{
    "subject": "A wholesale opportunity for Acme",
    "body": "Hi John,\n\n..."
}

The output must be validated before being returned to React.

21. Generated Message Is Editable

The generated message must not be read-only.

The user can edit:

Subject
Body

before copying or sending.

22. AI Refinement Actions (FUTURE / PLANNED — not implemented)

IMPORTANT SCOPE NOTE:
- PRE-GENERATION tone/length controls ARE IMPLEMENTED. The composer lets the
  user choose Tone (Professional/Friendly/Persuasive/Casual/Consultative/Direct)
  and Length (Short/Medium/Detailed) BEFORE generation. These are pre-generation
  settings that feed the initial AI call and are NOT "refinement actions".
- POST-GENERATION REFINEMENT ACTIONS ARE FUTURE / PLANNED and NOT part of the
  current implementation. When eventually built, they will let the user quickly
  re-edit an already-generated message. Example planned actions:

    [Make Shorter]
    [Make More Persuasive]
    [Make Friendlier]
    [Make More Professional]
    [Add a CTA]
    [Rewrite]

Credit rule (preserved for when this is implemented): each post-generation
refinement/regeneration that actually invokes the AI is considered a new
generation and therefore consumes 1 AI-gen credit. This must be explicitly
enforced at implementation time.

Do not implement these refinement actions in the current scope.

23. Persistence

Generated messages must be persisted.

Create:

generated_messages

Each generation should create a record.

This allows the system to provide message history without requiring a separate history table.

24. generated_messages Table

Recommended structure:

generated_messages
------------------
id
user_id
contact_id
email_id
instruction
tone
length
personalization_mode
selected_context
subject
body
provider
model
credit_transaction_id
created_at
updated_at
Field meanings
user_id

User who generated the message.

Foreign key to the existing users table.

contact_id

Existing contact/person targeted by the message.

Use the existing contact entity represented by the application's current schema.

Do not create a duplicate contact table.

email_id

Reference to the selected target email if the existing schema has a dedicated email entity.

If email addresses are currently represented differently in the existing application, adapt this field to the existing schema rather than creating duplicate email infrastructure.

instruction

Original user instruction.

tone

Tone used.

length

Length setting used.

personalization_mode

For example:

recommended
manual
selected_context

JSON snapshot containing the actual contact context used for generation.

subject

Generated/editable subject.

body

Generated/editable message body.

provider

AI provider used.

model

AI model used.

credit_transaction_id

Links the generation to its expenditure transaction.

25. Database Migration — generated_messages

Create a Laravel migration for:

generated_messages

The migration must:

Create the table
Add foreign keys where compatible with existing schema
Add appropriate indexes
Use JSON for the context snapshot
Add timestamps

Conceptually:

Schema::create('generated_messages', function (Blueprint $table) {
    $table->id();

    $table->foreignId('user_id')
        ->constrained()
        ->cascadeOnDelete();

    $table->foreignId('contact_id')
        ->constrained(/* existing contact table */)
        ->cascadeOnDelete();

    // Adapt to actual existing email schema.
    $table->foreignId('email_id')
        ->nullable();

    $table->text('instruction');

    $table->string('tone')->nullable();

    $table->string('length')->nullable();

    $table->string('personalization_mode');

    $table->json('selected_context');

    $table->text('subject')->nullable();

    $table->longText('body');

    $table->string('provider')->nullable();

    $table->string('model')->nullable();

    $table->foreignId('credit_transaction_id')
        ->nullable()
        ->constrained('credit_transactions')
        ->nullOnDelete();

    $table->timestamps();

    $table->index(['user_id', 'contact_id']);
});

Important: The exact contact_id and email_id foreign keys must be adapted to the existing application's actual contact/email schema. Do not invent a new contact/email table if one already exists.

26. Credit Transaction Migration

The existing credit_transactions.type currently supports:

monthly
topup
reveal_credit_deduction
refund

Modify the existing schema to add the AI-gen types:

ai_gen_monthly_credit
ai_gen_topup_credit
ai_gen_credit_deduction
ai_gen_credit_refund

Final enum (shared credit_transactions ledger, distinguishing the two wallets):

monthly
topup
reveal_credit_deduction
refund
ai_gen_monthly_credit
ai_gen_topup_credit
ai_gen_credit_deduction
ai_gen_credit_refund

The former generation_deduction type is renamed to ai_gen_credit_deduction (legacy rows are
renamed in the migration). The migration must be backwards-compatible with
existing transaction records — never remove or rename the existing reveal types
(monthly, topup, reveal_credit_deduction, refund).

27. Subscription Plan AI Generation Limit

A commercial requirement now exists for a SEPARATE AI generation allowance,
so (contrary to the earlier note) an AI-gen limit is added to subscription_plans:

subscription_plans.ai_gen_limit

This is the default MONTHLY AI generation allowance for a plan.

Current values:

free     = 100
starter  = 300
business = 500

Do not add other AI-only quota fields.

For the current design:

SubscriptionPlan.reveal_monthly_credits → reveal credit wallet → reveal/export
SubscriptionPlan.ai_gen_limit     → AI-gen wallet      → AI generation

The two wallets are independent. AI generation consumes the AI-gen wallet.

28. User AI Generation Credit Columns

AI generation has its OWN credit wallet on users:

users.ai_gen_monthly_credits   (monthly allowance, resets monthly = plan.ai_gen_limit)
users.ai_gen_topup_credits     (never-resetting top-up pool)
users.ai_gen_last_reset_at

These mirror the reveal wallet (reveal_monthly_credits / reveal_topup_credits / last_credit_reset_at).

The reveal wallet:

reveal_monthly_credits
reveal_topup_credits

remains the balance for reveal/export. No single shared balance is used.

29. Message History

No separate history table is required for V1.

History is derived from:

generated_messages

Example query:

WHERE user_id = current_user
AND contact_id = selected_contact
ORDER BY created_at DESC

The UI can show:

Message History

Today
- Soap product introduction
- Wholesale partnership

Yesterday
- Product introduction
30. Message History Actions

V1 may support:

View
Copy
Restore

Potential future actions:

Regenerate
Delete
Create variation

Do not introduce version tables in V1 unless required by implementation.

31. API Design

The API should be REST-oriented and follow existing Laravel API conventions.

Load composer context
GET /api/contacts/{contact}/message-context

Response should contain:

Contact identity
Available emails
Current position
Employment history
Skills
Other supported personalization data
Existing generation history summary if appropriate
32. Generate Message
POST /api/contacts/{contact}/generate-message

Request:

{
    "email": "john@acme.com",
    "instruction": "Introduce our soap products and ask about wholesale distribution.",
    "personalization_mode": "manual",
    "context": {
        "current_position": true,
        "experience_ids": [15, 21],
        "skills": ["Digital Marketing", "SEO"]
    },
    "tone": "professional",
    "length": "short"
}

Note: `email` is the selected target address as a string. The existing schema has
no dedicated per-email entity, so the chosen address is sent directly (the
backend accepts either a discovered address or a valid custom address). In manual
personalization mode, experience/education ids and skill strings are validated
against the contact.

Laravel must validate:

Authenticated user
User has access to contact
Selected email belongs to contact
Selected employment records belong to contact
Selected skills belong to contact
Valid tone
Valid length
Valid personalization mode
Non-empty instruction
Sufficient credits

Do not trust IDs supplied by React.

33. Generation Response

Example:

{
    "success": true,
    "message": {
        "id": 123,
        "subject": "A wholesale opportunity for Acme",
        "body": "Hi John,\n\n...",
        "email": "john@acme.com"
    },
    "credits": {
        "remaining": 24
    }
}

The exact response format should follow existing API conventions.

34. Get Message History
GET /api/contacts/{contact}/generated-messages

Return generated messages belonging to the authenticated user and selected contact.

Never expose another user's generated messages.

35. Get a Generated Message
GET /api/generated-messages/{generatedMessage}

Authorization must verify ownership.

36. Update Generated Message

Because the user can edit the result, support updating the persisted subject/body.

Conceptually:

PATCH /api/generated-messages/{generatedMessage}

Editable fields:

subject
body

Editing does not consume a credit.

37. Copy

Copying requires no backend expenditure.

The frontend can use the browser clipboard API.

No credit is consumed.

38. Send Email

V1 uses the local email client.

Conceptually:

mailto:

with:

recipient
subject
body

The backend does not send the email.

No email provider integration is required for V1.

39. Send Does Not Consume a Credit

The credit is consumed for AI generation, not sending.

Therefore:

Generate → -1 credit
Edit → 0
Copy → 0
Send → 0
40. React Composer

The composer should be a substantial panel/page rather than a tiny modal.

Recommended layout:

┌─────────────────────────────────────────────┐
│ Create AI Message                           │
├─────────────────────────────────────────────┤
│ Contact                                     │
│ John Smith                                  │
│ Marketing Director — Acme Ltd               │
│                                             │
│ Target Email                                │
│ ● john@acme.com                             │
│ ○ john.smith@acme.co.uk                     │
│                                             │
│ Personalization                             │
│ ● AI Recommended                            │
│ ○ Customize                                 │
│                                             │
│ [Selected context...]                       │
│                                             │
│ What do you want to say?                    │
│ ┌─────────────────────────────────────────┐ │
│ │ Introduce our soap products...          │ │
│ └─────────────────────────────────────────┘ │
│                                             │
│ Tone       [Professional ▼]                │
│ Length     [Short ▼]                       │
│                                             │
│          [✨ Generate Message]              │
└─────────────────────────────────────────────┘

After generation:

Generated Message

Subject
[editable]

Message
[editable]

AI Actions (FUTURE / PLANNED)
[Shorter] [Persuasive] [Friendlier] [Rewrite] -

[Copy]                         [Send Email]
41. Loading State

During generation:

Generating personalized message...

Disable duplicate generation requests.

Do not allow the user to accidentally submit multiple simultaneous generations.

42. Credit UI

The composer should make the cost understandable.

For example:

✨ Generate Message
Uses 1 credit

If the user has insufficient credits:

Not enough credits.

You need 1 credit to generate this message.

[Top Up Credits]

The top-up action should connect to the existing top-up system — link the
"Top Up Credits" action to the Credits page (/credits), which hosts the
per-wallet top-up buttons. Do not create a new top-up workflow inside the
composer.

43. Security

All endpoints must use the existing authentication system.

The backend must enforce authorization.

A user must not be able to:

Generate using another user's contact
Access another user's generated message
Use another contact's employment record
Use another contact's skills
Select another user's email
Spend another user's credits

Never rely solely on React-side validation.

44. Data Privacy

Only the minimum relevant contact information required for the generation should be sent to the AI provider.

Do not automatically serialize the entire contact model.

The context builder determines what is transmitted.

45. AI Cost Control

The system should track:

Provider
Model
Generation
User
Contact
Timestamp

If provider responses expose token usage, store token usage where appropriate for future cost analysis.

This is not required to calculate the user-facing credit cost.

The user's application cost remains:

1 generation = 1 credit
46. AI Generation Metadata

The generated message should preserve enough information to understand how it was generated.

At minimum:

instruction
tone
length
personalization_mode
selected_context
provider
model

This enables future debugging and analytics.

47. Existing Plan System Integration

Plans are DB-driven and Stripe-ready (the subscription_plans schema adopts the
plan_catalog/billing patterns from b2b_launch_layer_db). subscription_plans holds:

    slug, code, name, price (monthly), annual_price, currency,
    reveal_monthly_credits (reveal), monthly_search_limit (= monthly_searches), daily_search_limit,
    ai_gen_limit, max_results_per_query,
    stripe_product_id, stripe_monthly_price_id, stripe_annual_price_id, is_active

Current active plans: Starter ($19/mo), Pro ($49/mo), Enterprise ($99/mo).

max_results_per_query is ENFORCED server-side on /api/people/search: the cap is
resolved from the authenticated user's CURRENT plan (never the frontend) and
applied as the result limit on BOTH the local and advanced search paths.

monthly_searches and daily_search_limit are ALSO enforced server-side on
/api/people/search, before any search may run:

    allow search  <=>  monthly remaining > 0  AND  daily remaining > 0

Rejected searches (limit reached) deduct nothing. Monthly usage is derived from
SearchHistory rows since startOfMonth; daily usage is derived from SearchHistory
rows since startOfDay (both auto-reset at the calendar boundary — no manual op).

Do not create a separate AI subscription plan. Each plan provides BOTH wallets:

    SubscriptionPlan.reveal_monthly_credits → reveal wallet (reveal/export)
    SubscriptionPlan.ai_gen_limit     → AI-gen wallet (AI generation)

The AI feature adds: a new credit expenditure type (ai_gen_credit_deduction), an
independent AI-gen wallet, and its own top-up pool — while reusing the existing
plan/subscription infrastructure.

Plan listing/switching endpoints:

    GET /api/plans                  list active plans (Stripe-ready shape)
    PUT /api/user/subscription      switch plan (body: { plan: starter|pro|enterprise })

A plan switch resets the user's reveal_monthly_credits = plan.reveal_monthly_credits and
ai_gen_monthly_credits = plan.ai_gen_limit (no real billing until Stripe is wired).

47b. My Contacts

When a user reveals an email or phone for a contact, that contact is inserted
into the user's my_contacts table (source='reveal', is_revealed=true). Expose
those saved contacts to the authenticated user:

    GET /api/my-contacts

    -> { contacts: [...] } each with person details (name, company, position,
       location, email, phone, avatar, linkedin), reveal status, and timestamps.
    Each contact includes a per-type reveal map: revealed: { email: bool, phone: bool }
    (derived from revealed_contacts by person_id + type), so the frontend can show
    per-type reveal buttons on My Contacts cards.

Only the authenticated user's own my_contacts rows are returned (ownership is
enforced server-side). Backs the frontend "My Contacts" page.

48. Top-Up Integration

There are TWO independent top-up pools, mirroring the two wallets:

    Reveal top-up -> users.reveal_topup_credits      (CreditTransaction.type: 'topup')
    AI-gen top-up -> users.ai_gen_topup_credits        (CreditTransaction.type: 'ai_gen_topup_credit')

Deduction order for each wallet is monthly first, then its own top-up pool:

    Reveal:  reveal_monthly_credits -> reveal_topup_credits
    AI-gen:  ai_gen_monthly_credits  -> ai_gen_topup_credits

A generation is denied only when ai_gen_monthly_credits + ai_gen_topup_credits == 0.
A reveal is denied only when reveal_monthly_credits + reveal_topup_credits == 0.

The top-up system (Stripe-ready):

    topup_packages
        id, name, credits, wallet ('reveal' | 'ai_gen'), price,
        stripe_price_id (reserved for Stripe),
        payment_gateway_required (bool, default false),
        is_active

    GET  /api/topup-packages          list active packages (?wallet=reveal|ai_gen)
    POST /api/topup/purchase          body: { package_id } -> credit the package's wallet

    A package with payment_gateway_required = true is a paid package: the
    backend returns payment_required=true and does NOT credit it until a real
    gateway confirms payment (safe by default — no accidental free credits).
    A package with payment_gateway_required = false is credited immediately
    (direct-add, for internal/testing).

    TopUpService::purchase() is the Stripe-compatible entry point: it calls
    createPayment() which currently completes the credit add directly and
    returns stripe_checkout_url = null. To wire real payments, implement Stripe
    Checkout in createPayment() (returning the hosted URL) and call
    applyTopUp() from the webhook after payment confirmation. applyTopUp() is
    concurrency-safe (DB::transaction + lockForUpdate) and writes the
    CreditTransaction row.

    A purchase credits ONLY the package's wallet, and never touches the other.

49. Credit Transaction Relationship

The relationship should be:

User
 │
 ├── CreditTransactions
 │
 └── GeneratedMessages
          │
          └── CreditTransaction

A generated message should be traceable to the credit expenditure that paid for it.

50. Generation Lifecycle

The expected lifecycle is:

Request
  ↓
Authenticate
  ↓
Authorize contact
  ↓
Validate email/context
  ↓
Check credit
  ↓
Build context
  ↓
Build prompt
  ↓
Call AI provider
  ↓
Validate AI response
  ↓
Persist generated message
  ↓
Record ai_gen_credit_deduction
  ↓
Return message

The implementation must ensure the credit and message records remain consistent.

51. Existing Contact Reveal Must Remain Functional

Adding the new transaction type must not break:

reveal_credit_deduction

Existing contact reveal behavior must remain unchanged.

Regression testing is required.

52. Existing Top-Up Must Remain Functional

Adding:

ai_gen_credit_deduction

must not affect:

topup
monthly
refund

transaction behavior.

53. Existing Search Must Remain Independent

AI generation must not modify:

monthly_search_limit (monthly_searches)
daily_search_limit
SearchHistory
remaining_searches

A generation does not consume a search.
A search does not consume a credit.

The daily_search_limit entitlement coexists with the monthly allowance and
max_results_per_query; all three are independent and enforced on /api/people/search.

54. V1 Scope
Included
Contact selection
Multiple email selection
Current position selection
Individual employment-history selection
Individual skill selection
AI-recommended personalization
Manual personalization
Personalization preview
Free-form generation instruction
Tone
Length
AI generation
Generated subject/body
Editable result

NOTE: Regeneration/refinement actions are NOT in the current V1 scope — they are
Future/Planned (see §22). Pre-generation Tone/Length ARE in scope.
Generated message persistence
Message history
Credit deduction
AI-gen credit wallet (ai_gen_monthly_credits / ai_gen_topup_credits)
AI-gen top-up (Stripe-ready, payment_gateway_required flag)
Credits page (balances, searches, plan, top-up)
Copy
Local email client sending
Provider abstraction
Usage metadata
55. Explicitly Excluded From V1

Do not implement:

Gmail API
Outlook API
SMTP sending
Built-in email delivery
Open tracking
Click tracking
Email analytics
Automated campaigns
Automated follow-ups
Bulk AI generation
Bulk sending
CRM synchronization
AI conversational inbox
Separate AI subscription plans
Complex message-version tables
Automated email warm-up

These can be future features.

56. Testing Requirements
Backend

Test:

Authorization
User can generate for own contact
User cannot generate for another user's contact
User cannot access another user's generated message
Email selection
Valid email accepted
Invalid email rejected
Email belonging to another contact rejected
Personalization
Valid current position accepted
Invalid employment ID rejected
Employment record belonging to another contact rejected
Invalid skill ID rejected
Skill belonging to another contact rejected
Credits

Test (REVEAL wallet):

monthly credits available
monthly credits exhausted
top-up credits available
both exhausted

Verify:

monthly credits consumed first
top-up credits consumed second

Test (AI-GEN wallet):

ai_gen_monthly_credits credits available
ai_gen_monthly_credits exhausted, ai_gen_topup_credits available
both exhausted

Verify:

ai_gen_monthly_credits consumed first
ai_gen_topup_credits consumed second
generation never touches the reveal wallet
reveal never touches the AI-gen wallet

Test (top-up):

reveal package adds to reveal_topup_credits (type 'topup')
ai-gen package adds to ai_gen_topup_credits (type 'ai_gen_topup_credit')
payment_gateway_required package does NOT credit and returns payment_required

Generation

Verify:

successful generation → -1 AI-gen credit (ai_gen_credit_deduction row + generated_messages link)
failed generation → no permanent credit loss
Concurrency

Run simultaneous generation requests and verify:

No negative balance
No double spending
Correct transaction count
Persistence

Verify:

Generated message saved
Context snapshot saved
Correct user/contact/email relationships
Credit transaction linked
57. Frontend Testing

Test:

Composer opens from contact
Contact information loads
Multiple emails render
One email can be selected
AI recommendation mode works
Manual personalization works
Individual employment records selectable
Individual skills selectable
Instruction required
Tone selection
Length selection
Loading state
Generated result displayed
Subject editable
Body editable
Refinement actions (FUTURE / PLANNED — Tone/Length are pre-generation, not refinement)
Copy
Send
Insufficient-credit state
Existing top-up navigation
Message history
Restore/view
58. Implementation Phases
Phase 1 — Database

Create:

generated_messages

Alter:

credit_transactions

to add:

ai_gen_monthly_credit, ai_gen_topup_credit, ai_gen_credit_deduction, ai_gen_credit_refund

(and add the AI-gen wallet columns ai_gen_monthly_credits / ai_gen_topup_credits to users,
and ai_gen_limit to subscription_plans)

Do not modify unrelated tables.

Phase 2 — Backend domain

Implement:

ContactMessageContextBuilder
MessageGenerationService
AIProvider interface
GeneratedMessage model

Reuse existing credit behavior.

Phase 3 — API

Implement:

GET  /contacts/{contact}/message-context
POST /contacts/{contact}/generate-message
GET  /contacts/{contact}/generated-messages
GET  /generated-messages/{id}
PATCH /generated-messages/{id}

Adapt endpoint naming to existing API conventions.

Phase 4 — React Composer

Implement:

Contact summary
Email selector
Personalization selector
Instruction
Tone
Length
Generate
Phase 5 — Generated Message UX

Implement:

Editable subject
Editable body
AI refinement actions (FUTURE / PLANNED — see §22; Tone/Length are pre-generation)
Copy
Send
Phase 6 — History

Implement:

Generated message history
View
Restore
Phase 7 — Integration Testing

Verify:

Contact
 ↓
Composer
 ↓
Personalization
 ↓
AI
 ↓
Credit deduction
 ↓
Persistence
 ↓
History
 ↓
Copy/Send

and regression-test:

Search
Reveal
Top-up
Subscription
59. Important Implementation Rules for Coding Agent

The coding agent must follow these rules:

Do not rebuild the existing application.
Do not create a new credit system from base — the AI-gen credit system is a
    CLONE of the existing reveal credit system (AiGenCreditService mirrors
    CreditService; same lockForUpdate + deduct-monthly-then-topup pattern), reusing
    the shared credit_transactions ledger. Never alter the existing reveal system.
Do not create a new top-up system from base — the AI-gen top-up reuses the same
    topup_packages / purchase pattern as reveal, distinguished by a wallet column.
Do not create a separate AI quota.
Do not make AI generation consume search quota.
Do not modify existing reveal charging behavior unnecessarily.
Reuse existing authentication and authorization.
Reuse existing contact/person relationships.
Do not duplicate contact data unnecessarily.
Do not send the entire raw contact model to the AI.
Validate all selected IDs server-side.
Never trust React-side authorization.
Do not allow AI to invent contact facts.
Do not permanently charge failed generations.
Prevent concurrent requests from double-spending credits.
Persist every successful generation.
Link the generation expenditure to the generated message.
One AI generation/refinement = one credit.
Editing, copying, and sending do not consume credits.
Do not implement V2 functionality listed under V1 exclusions.
60. Final Architecture

The completed feature should conceptually fit into the existing system as follows:

                         EXISTING B2B SAAS
                                │
          ┌─────────────────────┼─────────────────────┐
          │                     │                     │
       Contacts              Plans                Credits
          │                     │                     │
          │               Search Quota          Credit Wallet
          │                     │                     │
          │               Search only          monthly + topup
          │                                           │
          │                              ┌────────────┴───────────┐
          │                              │                        │
          │                         Contact Reveal          AI Generation
          │                              │                        │
          │                         -1 credit                -1 credit
          │                              │                        │
          │                              └────────────┬───────────┘
          │                                           │
          │                                    CreditTransaction
          │                                           │
          └────────────────────┐                      │
                               ▼                      ▼
                       AI Message Composer      Generated Message
                               │                      │
                    ┌──────────┼──────────┐           │
                    │          │          │           │
                 Email    Personalization AI       History
                 Target       Context             │
                    │          │          │         │
                    └──────────┴──────────┘         │
                               │                    │
                               ▼                    │
                         AI Generation ─────────────┘
                               │
                               ▼
                       Editable Message
                         │           │
                       Copy        Send
                                     │
                                  mailto:
                                     │
                                     ▼
                             Local Email Client
Final design decision

The key principle is:

The AI Message Generator is a new capability inside the existing B2B SaaS, not a new subsystem for billing, credits, contacts, or email delivery.

It adds one new credit expenditure type (ai_gen_credit_deduction), one new independent AI-gen
credit wallet (users.ai_gen_monthly_credits + ai_gen_topup_credits) and one primary new persistence
table (generated_messages), while reusing the existing infrastructure everywhere else.