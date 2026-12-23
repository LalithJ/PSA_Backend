<?php

namespace Tests\Feature;

use App\Models\SubscriptionPlan;
use App\Models\TopupPackage;
use App\Models\User;
use App\Services\TopUpService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Schema;
use Stripe\WebhookSignature;
use Tests\TestCase;

class StripeCheckoutWebhookTest extends TestCase
{
    use RefreshDatabase {
        refreshDatabase as protected baseRefresh;
    }

    protected function refreshDatabase(): void
    {
        // no-op: schema created in setUp()
    }

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['personal_access_tokens', 'user_profiles', 'search_history', 'topup_packages', 'subscription_plans', 'stripe_processed_events', 'payment_unfulfilled_events', 'users'] as $t) {
            Schema::dropIfExists($t);
        }

        Schema::create('payment_unfulfilled_events', function ($t) {
            $t->id();
            $t->string('provider', 32);
            $t->string('event_id', 255);
            $t->string('event_type', 64)->nullable();
            $t->string('event_kind', 32);
            $t->string('reference', 255)->nullable();
            $t->json('metadata')->nullable();
            $t->string('reason', 64);
            $t->string('status', 16)->default('pending');
            $t->timestamp('replayed_at')->nullable();
            $t->timestamps();
            $t->unique(['provider', 'event_id']);
        });

        Schema::create('stripe_processed_events', function ($t) {
            $t->string('event_id')->primary();
            $t->string('type')->nullable();
            $t->timestamp('processed_at')->nullable();
            $t->timestamps();
        });

        Schema::create('users', function ($t) {
            $t->id();
            $t->string('first_name')->nullable();
            $t->string('last_name')->nullable();
            $t->string('name')->nullable();
            $t->string('email')->unique();
            $t->string('password');
            $t->foreignId('subscription_plan_id')->nullable();
            $t->integer('reveal_monthly_credits')->default(0);
            $t->integer('reveal_topup_credits')->default(0);
            $t->integer('ai_gen_monthly_credits')->default(0);
            $t->integer('ai_gen_topup_credits')->default(0);
            $t->timestamp('subscription_expires_at')->nullable();
            $t->timestamps();
        });

        Schema::create('subscription_plans', function ($t) {
            $t->id();
            $t->string('slug')->unique();
            $t->string('code')->nullable();
            $t->string('name');
            $t->integer('reveal_monthly_credits');
            $t->integer('monthly_search_limit');
            $t->integer('daily_search_limit')->default(0);
            $t->integer('ai_gen_limit')->default(0);
            $t->integer('max_results_per_query')->default(30);
            $t->decimal('price', 8, 2);
            $t->decimal('annual_price', 8, 2)->default(0);
            $t->string('currency', 3)->default('USD');
            $t->string('stripe_product_id')->nullable();
            $t->string('stripe_monthly_price_id')->nullable();
            $t->string('stripe_annual_price_id')->nullable();
            $t->boolean('is_active')->default(true);
            $t->boolean('payment_gateway_required')->default(false);
            $t->timestamps();
        });

        Schema::create('topup_packages', function ($t) {
            $t->id();
            $t->string('name');
            $t->integer('credits');
            $t->string('wallet')->default('reveal');
            $t->boolean('payment_gateway_required')->default(false);
            $t->decimal('price', 8, 2);
            $t->string('stripe_price_id')->nullable();
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });

        Schema::create('user_profiles', function ($t) {
            $t->uuid('id')->primary();
            $t->string('email')->nullable();
            $t->string('first_name')->nullable();
            $t->string('last_name')->nullable();
            $t->string('avatar_url')->nullable();
            $t->text('bio')->nullable();
            $t->string('phone')->nullable();
            $t->string('location')->nullable();
            $t->enum('role', ['admin', 'user', 'premium'])->default('user');
            $t->enum('subscription_plan', ['free', 'basic', 'premium', 'enterprise'])->default('free');
            $t->timestamp('subscription_expires_at')->nullable();
            $t->timestamp('last_login_at')->nullable();
            $t->foreignId('user_id')->nullable()->constrained('users')->onDelete('cascade');
            $t->timestamps();
        });

        Schema::create('search_history', function ($t) {
            $t->id();
            $t->foreignId('user_id')->constrained('users')->onDelete('cascade');
            $t->string('query')->nullable();
            $t->json('filters')->nullable();
            $t->timestamps();
        });

        Schema::create('credit_transactions', function ($t) {
            $t->id();
            $t->foreignId('user_id')->constrained('users')->onDelete('cascade');
            $t->integer('amount');
            $t->string('type');
            $t->string('description')->nullable();
            $t->string('reference_id')->nullable();
            $t->timestamps();
        });

        Schema::create('personal_access_tokens', function ($t) {
            $t->id();
            $t->morphs('tokenable');
            $t->string('name');
            $t->string('token', 64)->unique();
            $t->text('abilities')->nullable();
            $t->timestamp('last_used_at')->nullable();
            $t->timestamp('expires_at')->nullable();
            $t->timestamps();
        });

        $now = now();
        $plans = [
            ['slug' => 'starter', 'code' => 'starter', 'name' => 'Starter', 'reveal_monthly_credits' => 300, 'monthly_search_limit' => 1000, 'daily_search_limit' => 200, 'ai_gen_limit' => 300, 'max_results_per_query' => 30, 'price' => 15.00, 'annual_price' => 0.00, 'currency' => 'USD', 'stripe_monthly_price_id' => 'price_start_m', 'stripe_annual_price_id' => 'price_start_a', 'is_active' => true, 'payment_gateway_required' => true, 'created_at' => $now, 'updated_at' => $now],
            ['slug' => 'pro', 'code' => 'pro', 'name' => 'Pro', 'reveal_monthly_credits' => 1000, 'monthly_search_limit' => 10000, 'daily_search_limit' => 800, 'ai_gen_limit' => 1000, 'max_results_per_query' => 50, 'price' => 39.00, 'annual_price' => 0.00, 'currency' => 'USD', 'stripe_monthly_price_id' => 'price_pro_m', 'stripe_annual_price_id' => 'price_pro_a', 'is_active' => true, 'payment_gateway_required' => false, 'created_at' => $now, 'updated_at' => $now],
        ];
        foreach ($plans as $p) {
            SubscriptionPlan::create($p);
        }

        Config::set('cashier.secret', 'sk_test_fake');
        Config::set('cashier.webhook.secret', 'whsec_fake_test_secret');
        Config::set('stripe.base_url', 'http://localhost:5173');
        Config::set('stripe.success_url', '/credits');
        Config::set('stripe.cancel_url', '/credits');
    }

    private function makeUser(): User
    {
        return User::create([
            'first_name' => 'Stripe',
            'last_name' => 'Tester',
            'email' => fake()->unique()->safeEmail(),
            'password' => bcrypt('secret'),
            'subscription_plan_id' => SubscriptionPlan::where('slug', 'pro')->value('id'),
            'reveal_monthly_credits' => 10,
            'reveal_topup_credits' => 0,
            'ai_gen_monthly_credits' => 5,
            'ai_gen_topup_credits' => 0,
        ]);
    }

    /**
     * Bind a fake Stripe client onto the container as Stripe\StripeClient so
     * Cashier::stripe()->checkout->sessions->create() resolves to our fake and
     * no real network call happens. Captures the params passed to create().
     */
    private function fakeStripeClient(?\stdClass $session = null): array
    {
        $session = $session ?? (object) ['url' => 'https://checkout.stripe.com/c/pay/test_123', 'id' => 'cs_test_123'];

        $captured = [];
        $sessions = new class($captured, $session) {
            public array $captured;
            public object $session;

            public function __construct(array &$captured, object $session)
            {
                $this->captured = &$captured;
                $this->session = $session;
            }

            public function create(array $params): object
            {
                $this->captured[] = $params;

                return $this->session;
            }
        };

        $checkout = (object) ['sessions' => $sessions];
        $client = new class($checkout) {
            public object $checkout;

            public function __construct(object $checkout)
            {
                $this->checkout = $checkout;
            }
        };

        return ['client' => $client, 'captured' => &$sessions->captured];
    }

    // ---- Checkout creation: top-up ----------------------------------------

    public function test_topup_gateway_package_creates_checkout_and_does_not_credit(): void
    {
        $user = $this->makeUser();
        $package = TopupPackage::create([
            'name' => 'Reveal 100',
            'credits' => 100,
            'wallet' => 'reveal',
            'price' => 9.00,
            'stripe_price_id' => 'price_reveal_100',
            'payment_gateway_required' => true,
            'is_active' => true,
        ]);

        $fake = $this->fakeStripeClient();
        $service = new TopUpService($fake['client']);

        $result = $service->purchase($user->id, $package->id);

        $this->assertFalse($result['applied']);
        $this->assertTrue($result['payment_required']);
        $this->assertSame('https://checkout.stripe.com/c/pay/test_123', $result['stripe_checkout_url']);

        $params = $fake['captured'][0];
        $this->assertSame('payment', $params['mode']);
        $this->assertSame('price_reveal_100', $params['line_items'][0]['price']);
        $this->assertSame('1', $params['metadata']['user_id']);
        $this->assertSame((string) $package->id, $params['metadata']['package_id']);
        $this->assertStringContainsString('/credits', $params['success_url']);
        $this->assertStringContainsString('/credits', $params['cancel_url']);

        // No direct credit and no ledger row.
        $user->refresh();
        $this->assertSame(0, $user->reveal_topup_credits);
        $this->assertDatabaseCount('credit_transactions', 0);
    }

    // ---- Checkout creation: top-up (Stripe = top-ups only) ------------------

    /**
     * The top-up checkout keeps using the top-up overrides.
     */
    public function test_topup_checkout_uses_topup_absolute_overrides_only(): void
    {
        $user = $this->makeUser();
        $package = TopupPackage::create([
            'name' => 'Reveal 100',
            'credits' => 100,
            'wallet' => 'reveal',
            'price' => 9.00,
            'stripe_price_id' => 'price_reveal_100',
            'payment_gateway_required' => true,
            'is_active' => true,
        ]);

        Config::set('stripe.success_url_absolute', 'https://topup.example.com/success');
        Config::set('stripe.cancel_url_absolute', 'https://topup.example.com/cancel');

        $fake = $this->fakeStripeClient();
        $service = new TopUpService($fake['client']);

        $service->purchase($user->id, $package->id);

        $params = $fake['captured'][0];
        $this->assertSame('https://topup.example.com/success', $params['success_url']);
        $this->assertSame('https://topup.example.com/cancel', $params['cancel_url']);
    }

    // ---- Webhook: top-up fulfillment --------------------------------------

    private function signedPayload(array $eventBody): array
    {
        $payload = json_encode($eventBody);
        $secret = Config::get('cashier.webhook.secret');
        $time = time();
        // verifyHeader signs "{timestamp}.{payload}" — use ONE timestamp for
        // both the header and the signed payload.
        $signature = $this->rawSignature($time . '.' . $payload, $secret);
        $header = "t={$time},v1={$signature}";

        return ['payload' => $payload, 'header' => $header];
    }

    private function postRaw(string $uri, string $payload, string $header)
    {
        return $this->call('POST', $uri, [], [], [], [
            'HTTP_Stripe-Signature' => $header,
            'CONTENT_TYPE' => 'application/json',
        ], $payload);
    }

    /**
     * Pure HMAC-SHA256 of the given already-signed payload (which must include
     * the "{timestamp}." prefix exactly as WebhookSignature::verifyHeader uses).
     */
    private function rawSignature(string $signedPayload, string $secret): string
    {
        $ref = new \ReflectionMethod(\Stripe\WebhookSignature::class, 'computeSignature');
        $ref->setAccessible(true);

        return $ref->invoke(null, $signedPayload, $secret);
    }

    public function test_webhook_topup_completed_applies_credits(): void
    {
        $user = $this->makeUser();
        $package = TopupPackage::create([
            'name' => 'Reveal 100',
            'credits' => 100,
            'wallet' => 'reveal',
            'price' => 9.00,
            'stripe_price_id' => 'price_reveal_100',
            'payment_gateway_required' => true,
            'is_active' => true,
        ]);

        $event = [
            'id' => 'evt_test_1',
            'object' => 'event',
            'type' => 'checkout.session.completed',
            'data' => [
                'object' => [
                    'id' => 'cs_test_123',
                    'object' => 'checkout.session',
                    'payment_status' => 'paid',
                    'amount_subtotal' => 900,
                    'currency' => 'usd',
                    'line_items' => ['data' => [['price' => ['id' => 'price_reveal_100']]]],
                    'metadata' => [
                        'user_id' => (string) $user->id,
                        'package_id' => (string) $package->id,
                    ],
                ],
            ],
        ];

        $signed = $this->signedPayload($event);
        $payload = $signed['payload'];
        $header = $signed['header'];

        $this->postRaw('/api/stripe/webhook', $payload, $header)->assertOk();

        $user->refresh();
        $this->assertSame(100, $user->reveal_topup_credits);
        $this->assertDatabaseHas('credit_transactions', [
            'user_id' => $user->id,
            'type' => 'reveal_topup_credit',
            'amount' => 100,
        ]);
    }

    /**
     * A top-up webhook whose package no longer exists must be acknowledged,
     * credit nothing, and leave a warning in the log (no silent drop).
     */
    public function test_webhook_topup_with_missing_package_logs_a_warning_and_credits_nothing(): void
    {
        $user = $this->makeUser();
        \Illuminate\Support\Facades\Log::spy();

        $event = [
            'id' => 'evt_test_missing_pkg',
            'object' => 'event',
            'type' => 'checkout.session.completed',
            'data' => [
                'object' => [
                    'id' => 'cs_test_missing',
                    'object' => 'checkout.session',
                    'payment_status' => 'paid',
                    'metadata' => [
                        'user_id' => (string) $user->id,
                        'package_id' => '999999',
                    ],
                ],
            ],
        ];

        $signed = $this->signedPayload($event);
        $this->postRaw('/api/stripe/webhook', $signed['payload'], $signed['header'])->assertOk();

        $user->refresh();
        $this->assertSame(0, $user->reveal_topup_credits);
        $this->assertDatabaseCount('credit_transactions', 0);
        \Illuminate\Support\Facades\Log::shouldHaveReceived('warning')->once();

        // F6: the event is dead-lettered before the 200 so it can be replayed.
        $this->assertDatabaseHas('payment_unfulfilled_events', [
            'provider' => 'stripe',
            'event_id' => 'evt_test_missing_pkg',
            'event_kind' => 'topup',
            'reason' => 'missing_package',
            'status' => 'pending',
            'reference' => 'cs_test_missing',
        ]);
    }

    public function test_webhook_topup_with_missing_user_is_dead_lettered(): void
    {
        $user = $this->makeUser();
        $package = TopupPackage::create([
            'name' => 'Reveal 100',
            'credits' => 100,
            'wallet' => 'reveal',
            'price' => 9.00,
            'stripe_price_id' => 'price_reveal_100',
            'payment_gateway_required' => true,
            'is_active' => true,
        ]);

        $event = [
            'id' => 'evt_test_missing_user',
            'object' => 'event',
            'type' => 'checkout.session.completed',
            'data' => [
                'object' => [
                    'id' => 'cs_test_missing_user',
                    'object' => 'checkout.session',
                    'payment_status' => 'paid',
                    'metadata' => [
                        'package_id' => (string) $package->id,
                    ],
                ],
            ],
        ];

        $signed = $this->signedPayload($event);
        $this->postRaw('/api/stripe/webhook', $signed['payload'], $signed['header'])->assertOk();

        $this->assertDatabaseHas('payment_unfulfilled_events', [
            'provider' => 'stripe',
            'event_id' => 'evt_test_missing_user',
            'reason' => 'missing_user',
        ]);
        $this->assertDatabaseCount('credit_transactions', 0);
    }

    public function test_webhook_dead_letter_insert_failure_returns_500_and_releases_the_claim(): void
    {
        $user = $this->makeUser();

        $this->app->instance(\App\Services\Payments\UnfulfilledPayments::class, new class extends \App\Services\Payments\UnfulfilledPayments {
            public function record(string $provider, string $eventId, string $eventKind, array $data): bool
            {
                throw new \RuntimeException('dead-letter table unavailable');
            }
        });

        $event = [
            'id' => 'evt_test_deadletter_fail',
            'object' => 'event',
            'type' => 'checkout.session.completed',
            'data' => [
                'object' => [
                    'id' => 'cs_test_dl_fail',
                    'object' => 'checkout.session',
                    'payment_status' => 'paid',
                    'metadata' => [
                        'user_id' => (string) $user->id,
                        'package_id' => '999999',
                    ],
                ],
            ],
        ];

        $signed = $this->signedPayload($event);
        $this->postRaw('/api/stripe/webhook', $signed['payload'], $signed['header'])->assertStatus(500);

        // The claim must be released so Stripe's retry can try again.
        $this->assertDatabaseMissing('stripe_processed_events', ['event_id' => 'evt_test_deadletter_fail']);
    }

    public function test_webhook_topup_records_the_session_id_as_the_ledger_reference(): void
    {
        $user = $this->makeUser();
        $package = TopupPackage::create([
            'name' => 'Reveal 100',
            'credits' => 100,
            'wallet' => 'reveal',
            'price' => 9.00,
            'stripe_price_id' => 'price_reveal_100',
            'payment_gateway_required' => true,
            'is_active' => true,
        ]);

        $event = [
            'id' => 'evt_test_ref',
            'object' => 'event',
            'type' => 'checkout.session.completed',
            'data' => [
                'object' => [
                    'id' => 'cs_test_ref_123',
                    'object' => 'checkout.session',
                    'payment_status' => 'paid',
                    'amount_subtotal' => 900,
                    'currency' => 'usd',
                    'line_items' => ['data' => [['price' => ['id' => 'price_reveal_100']]]],
                    'metadata' => [
                        'user_id' => (string) $user->id,
                        'package_id' => (string) $package->id,
                    ],
                ],
            ],
        ];

        $signed = $this->signedPayload($event);
        $this->postRaw('/api/stripe/webhook', $signed['payload'], $signed['header'])->assertOk();

        $this->assertDatabaseHas('credit_transactions', [
            'user_id' => $user->id,
            'reference_id' => 'cs_test_ref_123',
        ]);
    }

    public function test_unfulfilled_command_replays_a_stripe_topup_exactly_once(): void
    {
        $user = $this->makeUser();
        $package = TopupPackage::create([
            'name' => 'Reveal 100',
            'credits' => 100,
            'wallet' => 'reveal',
            'price' => 9.00,
            'payment_gateway_required' => true,
            'is_active' => true,
        ]);

        \Illuminate\Support\Facades\DB::table('payment_unfulfilled_events')->insert([
            'provider' => 'stripe',
            'event_id' => 'evt_replay_1',
            'event_type' => 'checkout.session.completed',
            'event_kind' => 'topup',
            'reference' => 'cs_replay_1',
            'metadata' => json_encode(['package_id' => $package->id, 'user_id' => $user->id]),
            'reason' => 'missing_package',
            'status' => 'pending',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Dry-run first: nothing changes.
        $this->artisan('payments:unfulfilled', ['--replay' => 'stripe:evt_replay_1'])->assertSuccessful();
        $this->assertSame(0, $user->fresh()->reveal_topup_credits);

        $this->artisan('payments:unfulfilled', ['--replay' => 'stripe:evt_replay_1', '--confirm' => true])->assertSuccessful();
        $this->assertSame(100, $user->fresh()->reveal_topup_credits);
        $this->assertDatabaseHas('payment_unfulfilled_events', ['event_id' => 'evt_replay_1', 'status' => 'replayed']);
        $this->assertDatabaseHas('credit_transactions', ['reference_id' => 'cs_replay_1']);

        // Second replay is a no-op.
        $this->artisan('payments:unfulfilled', ['--replay' => 'stripe:evt_replay_1', '--confirm' => true])->assertSuccessful();
        $this->assertSame(100, $user->fresh()->reveal_topup_credits);
    }

    /**
     * U6: the stripe replay path credits a top-up package only. A subscription
     * dead-letter row must be refused clearly and left pending (never credit a
     * top-up onto a plan event).
     */
    public function test_unfulfilled_command_refuses_to_replay_a_subscription_row_through_topup_replay(): void
    {
        $user = $this->makeUser();
        $package = TopupPackage::create([
            'name' => 'Reveal 100',
            'credits' => 100,
            'wallet' => 'reveal',
            'price' => 9.00,
            'payment_gateway_required' => true,
            'is_active' => true,
        ]);

        \Illuminate\Support\Facades\DB::table('payment_unfulfilled_events')->insert([
            'provider' => 'stripe',
            'event_id' => 'evt_sub_replay_1',
            'event_type' => 'checkout.session.completed',
            'event_kind' => 'subscription',
            'reference' => 'cs_sub_1',
            'metadata' => json_encode(['package_id' => $package->id, 'user_id' => $user->id]),
            'reason' => 'missing_plan',
            'status' => 'pending',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->artisan('payments:unfulfilled', ['--replay' => 'stripe:evt_sub_replay_1', '--confirm' => true])
            ->assertExitCode(1);

        $this->assertSame(0, $user->fresh()->reveal_topup_credits, 'a subscription row must never credit a top-up');
        $this->assertDatabaseHas('payment_unfulfilled_events', ['event_id' => 'evt_sub_replay_1', 'status' => 'pending']);
    }

    /**
     * Two different Stripe events for the SAME session (e.g. completed +
     * async_payment_succeeded) must credit only once: the session id is in the
     * ledger, so the second delivery is a 200 no-op.
     */
    public function test_two_events_for_the_same_session_credit_only_once(): void
    {
        $user = $this->makeUser();
        $package = $this->makeTopupPackage();

        $first = $this->signedPayload($this->paidTopUpEvent($user, $package, 'evt_same_session_1'));
        $this->postRaw('/api/stripe/webhook', $first['payload'], $first['header'])->assertOk();

        $second = $this->signedPayload($this->paidTopUpEvent($user, $package, 'evt_same_session_2'));
        $this->postRaw('/api/stripe/webhook', $second['payload'], $second['header'])->assertOk();

        $this->assertSame(100, $user->fresh()->reveal_topup_credits, 'The same session must never credit twice.');
        $this->assertSame(1, \Illuminate\Support\Facades\DB::table('credit_transactions')->where('reference_id', 'cs_test_123')->count());
    }

    /**
     * A dead-letter row must keep the user id even when it only existed in
     * client_reference_id.
     */
    public function test_missing_package_dead_letter_keeps_the_resolved_user_id(): void
    {
        $user = $this->makeUser();

        $event = [
            'id' => 'evt_test_client_ref',
            'object' => 'event',
            'type' => 'checkout.session.completed',
            'data' => [
                'object' => [
                    'id' => 'cs_test_client_ref',
                    'object' => 'checkout.session',
                    'payment_status' => 'paid',
                    'client_reference_id' => (string) $user->id,
                    'metadata' => [
                        'package_id' => '999999',
                    ],
                ],
            ],
        ];

        $signed = $this->signedPayload($event);
        $this->postRaw('/api/stripe/webhook', $signed['payload'], $signed['header'])->assertOk();

        $row = \Illuminate\Support\Facades\DB::table('payment_unfulfilled_events')->where('event_id', 'evt_test_client_ref')->first();
        $this->assertNotNull($row);
        $meta = json_decode((string) $row->metadata, true);
        $this->assertSame($user->id, $meta['user_id']);
    }

    public function test_unfulfilled_command_replays_a_missing_user_row_with_a_user_override(): void
    {
        $user = $this->makeUser();
        $package = $this->makeTopupPackage();

        \Illuminate\Support\Facades\DB::table('payment_unfulfilled_events')->insert([
            'provider' => 'stripe',
            'event_id' => 'evt_replay_user',
            'event_type' => 'checkout.session.completed',
            'event_kind' => 'topup',
            'reference' => 'cs_replay_user',
            'metadata' => json_encode(['package_id' => $package->id, 'user_id' => null]),
            'reason' => 'missing_user',
            'status' => 'pending',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Nonexistent override: fails cleanly and leaves the row pending.
        $this->artisan('payments:unfulfilled', [
            '--replay' => 'stripe:evt_replay_user',
            '--confirm' => true,
            '--user' => '999999',
        ])->assertFailed();

        $this->assertDatabaseHas('payment_unfulfilled_events', ['event_id' => 'evt_replay_user', 'status' => 'pending']);
        $this->assertSame(0, $user->fresh()->reveal_topup_credits);

        // Valid override: credits once.
        $this->artisan('payments:unfulfilled', [
            '--replay' => 'stripe:evt_replay_user',
            '--confirm' => true,
            '--user' => (string) $user->id,
        ])->assertSuccessful();

        $this->assertSame(100, $user->fresh()->reveal_topup_credits);
        $this->assertDatabaseHas('payment_unfulfilled_events', ['event_id' => 'evt_replay_user', 'status' => 'replayed']);
        $this->assertDatabaseHas('credit_transactions', ['reference_id' => 'cs_replay_user']);
    }

    public function test_webhook_subscription_checkout_event_applies_no_plan_and_is_dead_lettered(): void
    {
        $user = $this->makeUser();
        $starter = SubscriptionPlan::where('slug', 'starter')->first();
        $planBefore = $user->subscription_plan_id;
        $creditsBefore = $user->reveal_monthly_credits;

        $event = [
            'id' => 'evt_test_2',
            'object' => 'event',
            'type' => 'checkout.session.completed',
            'data' => [
                'object' => [
                    'id' => 'cs_test_456',
                    'object' => 'checkout.session',
                    'payment_status' => 'paid',
                    'mode' => 'subscription',
                    'metadata' => [
                        'user_id' => (string) $user->id,
                        'plan_id' => (string) $starter->id,
                    ],
                ],
            ],
        ];

        $signed = $this->signedPayload($event);
        $this->postRaw('/api/stripe/webhook', $signed['payload'], $signed['header'])->assertOk();

        $user->refresh();
        $this->assertSame($planBefore, $user->subscription_plan_id, 'no plan may be applied from Stripe');
        $this->assertSame($creditsBefore, $user->reveal_monthly_credits);
        $this->assertDatabaseHas('payment_unfulfilled_events', [
            'provider' => 'stripe',
            'event_id' => 'evt_test_2',
            'event_kind' => 'subscription',
            'reason' => 'stripe_subscriptions_retired',
            'status' => 'pending',
        ]);
    }

    public function test_webhook_customer_subscription_event_applies_no_plan_and_is_dead_lettered(): void
    {
        $user = $this->makeUser();
        $planBefore = $user->subscription_plan_id;

        $event = [
            'id' => 'evt_test_sub_updated',
            'object' => 'event',
            'type' => 'customer.subscription.updated',
            'data' => [
                'object' => [
                    'id' => 'sub_test_1',
                    'object' => 'subscription',
                    'customer' => 'cus_test_1',
                    'status' => 'active',
                ],
            ],
        ];

        $signed = $this->signedPayload($event);
        $this->postRaw('/api/stripe/webhook', $signed['payload'], $signed['header'])->assertOk();

        $user->refresh();
        $this->assertSame($planBefore, $user->subscription_plan_id, 'no plan may be applied from Stripe');
        $this->assertDatabaseHas('payment_unfulfilled_events', [
            'provider' => 'stripe',
            'event_id' => 'evt_test_sub_updated',
            'event_kind' => 'subscription',
            'reason' => 'stripe_subscriptions_retired',
        ]);
    }

    public function test_no_code_references_the_removed_stripe_subscription_methods(): void
    {
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(base_path('app')));
        $found = [];

        foreach ($files as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $code = file_get_contents($file->getPathname());
                foreach (['fulfilSubscription', 'subscriptions->subscribe(', 'SubscriptionService::subscribe', 'success_url_subscription', 'cancel_url_subscription', 'success_url_absolute_subscription', 'cancel_url_absolute_subscription'] as $needle) {
                    if (str_contains($code, $needle)) {
                        $found[] = $file->getPathname() . ' -> ' . $needle;
                    }
                }
            }
        }

        $this->assertSame([], $found, 'live code still references removed Stripe subscription methods');

        // SubscriptionService no longer has the Stripe checkout entry points.
        $service = file_get_contents(base_path('app/Services/SubscriptionService.php'));
        $this->assertStringNotContainsString('function subscribe(', $service);
        $this->assertStringNotContainsString('function createPayment(', $service);
        $this->assertStringNotContainsString('Cashier', $service);
    }

    public function test_webhook_topup_incomplete_metadata_alerts_ops_with_ids_only(): void
    {
        config(['jvzoo.ops_email' => null]); // force the alert fallback (Log::error)
        \Illuminate\Support\Facades\Log::spy();

        $user = $this->makeUser();

        $event = [
            'id' => 'evt_test_missing_pkg_alert',
            'object' => 'event',
            'type' => 'checkout.session.completed',
            'data' => [
                'object' => [
                    'id' => 'cs_test_missing_alert',
                    'object' => 'checkout.session',
                    'payment_status' => 'paid',
                    'metadata' => [
                        'user_id' => (string) $user->id,
                        'package_id' => '999999',
                    ],
                ],
            ],
        ];

        $signed = $this->signedPayload($event);
        $this->postRaw('/api/stripe/webhook', $signed['payload'], $signed['header'])->assertOk();

        $this->assertDatabaseHas('payment_unfulfilled_events', [
            'provider' => 'stripe',
            'event_id' => 'evt_test_missing_pkg_alert',
            'event_kind' => 'topup',
            'reason' => 'missing_package',
        ]);

        // The alert fired (OPS_ALERT_EMAIL is null here -> Log::error fallback).
        \Illuminate\Support\Facades\Log::shouldHaveReceived('error')
            ->withArgs(fn ($message) => str_contains((string) $message, 'Payment unfulfilled'))
            ->once();

        // The recorded metadata carries ids only (no card data).
        $row = \Illuminate\Support\Facades\DB::table('payment_unfulfilled_events')
            ->where('event_id', 'evt_test_missing_pkg_alert')->first();
        $meta = json_decode((string) $row->metadata, true);
        $keys = array_keys($meta);
        sort($keys);
        $this->assertSame(['package_id', 'session_id', 'user_id'], $keys);
    }

    public function test_webhook_paid_checkout_with_no_metadata_is_dead_lettered(): void
    {
        config(['jvzoo.ops_email' => null]);
        \Illuminate\Support\Facades\Log::spy();

        $event = [
            'id' => 'evt_test_no_metadata',
            'object' => 'event',
            'type' => 'checkout.session.completed',
            'data' => [
                'object' => [
                    'id' => 'cs_test_no_metadata',
                    'object' => 'checkout.session',
                    'payment_status' => 'paid',
                    'metadata' => [],
                ],
            ],
        ];

        $signed = $this->signedPayload($event);
        $this->postRaw('/api/stripe/webhook', $signed['payload'], $signed['header'])->assertOk();

        $this->assertDatabaseHas('payment_unfulfilled_events', [
            'provider' => 'stripe',
            'event_id' => 'evt_test_no_metadata',
            'event_kind' => 'topup',
            'reason' => 'missing_metadata',
        ]);
        $this->assertDatabaseCount('credit_transactions', 0);
    }

    public function test_webhook_invalid_signature_returns_400(): void
    {
        $user = $this->makeUser();

        $event = [
            'id' => 'evt_test_3',
            'object' => 'event',
            'type' => 'checkout.session.completed',
            'data' => ['object' => ['id' => 'cs_x', 'object' => 'checkout.session', 'metadata' => []]],
        ];
        $payload = json_encode($event);

        $this->postRaw('/api/stripe/webhook', $payload, 't=1234567890,v1=totally_wrong')->assertStatus(400);

        // Nothing applied.
        $user->refresh();
        $this->assertSame(0, $user->reveal_topup_credits);
    }

    // ---- Idempotency / payment gate (C1) ----------------------------------

    private function paidTopUpEvent(User $user, TopupPackage $package, string $eventId = 'evt_test_dup'): array
    {
        return [
            'id' => $eventId,
            'object' => 'event',
            'type' => 'checkout.session.completed',
            'data' => [
                'object' => [
                    'id' => 'cs_test_123',
                    'object' => 'checkout.session',
                    'payment_status' => 'paid',
                    'amount_subtotal' => (int) round(((float) $package->price) * 100),
                    'currency' => 'usd',
                    'line_items' => ['data' => [['price' => ['id' => (string) $package->stripe_price_id]]]],
                    'metadata' => [
                        'user_id' => (string) $user->id,
                        'package_id' => (string) $package->id,
                    ],
                ],
            ],
        ];
    }

    private function makeTopupPackage(): TopupPackage
    {
        return TopupPackage::create([
            'name' => 'Reveal 100',
            'credits' => 100,
            'wallet' => 'reveal',
            'price' => 9.00,
            'stripe_price_id' => 'price_reveal_100',
            'payment_gateway_required' => true,
            'is_active' => true,
        ]);
    }

    public function test_webhook_duplicate_delivery_credits_only_once(): void
    {
        $user = $this->makeUser();
        $package = $this->makeTopupPackage();
        $signed = $this->signedPayload($this->paidTopUpEvent($user, $package));

        $this->postRaw('/api/stripe/webhook', $signed['payload'], $signed['header'])
            ->assertOk()
            ->assertJsonPath('received', true);

        // Stripe retries the same event id (timeout / 5xx on our side).
        $this->postRaw('/api/stripe/webhook', $signed['payload'], $signed['header'])
            ->assertOk()
            ->assertJsonPath('duplicate', true);

        $user->refresh();
        $this->assertSame(100, $user->reveal_topup_credits);
        $this->assertDatabaseCount('credit_transactions', 1);
        $this->assertDatabaseCount('stripe_processed_events', 1);
    }

    public function test_webhook_unpaid_session_is_not_credited(): void
    {
        $user = $this->makeUser();
        $package = $this->makeTopupPackage();

        $event = $this->paidTopUpEvent($user, $package, 'evt_test_unpaid');
        $event['data']['object']['payment_status'] = 'unpaid';

        $signed = $this->signedPayload($event);

        $this->postRaw('/api/stripe/webhook', $signed['payload'], $signed['header'])
            ->assertOk()
            ->assertJsonPath('ignored', 'unpaid');

        $user->refresh();
        $this->assertSame(0, $user->reveal_topup_credits);
        $this->assertDatabaseCount('credit_transactions', 0);
        $this->assertDatabaseCount('stripe_processed_events', 0);
    }

    public function test_webhook_fulfilment_failure_releases_claim_and_returns_500(): void
    {
        $user = $this->makeUser();
        $package = $this->makeTopupPackage();
        $signed = $this->signedPayload($this->paidTopUpEvent($user, $package, 'evt_test_fail'));

        // Force the top-up service to fail, as a transient DB error would.
        // The controller instance (and its injected service) is cached on the
        // route, so the same object is reused for the retry.
        $fake = new class extends TopUpService {
            public bool $fail = true;

            public function __construct()
            {
            }

            public function applyTopUp(int $userId, TopupPackage $package, ?string $referenceId = null): bool
            {
                if ($this->fail) {
                    throw new \RuntimeException('transient failure');
                }

                return parent::applyTopUp($userId, $package, $referenceId);
            }
        };

        $this->app->instance(TopUpService::class, $fake);

        $this->postRaw('/api/stripe/webhook', $signed['payload'], $signed['header'])
            ->assertStatus(500);

        $user->refresh();
        $this->assertSame(0, $user->reveal_topup_credits);
        $this->assertDatabaseCount('stripe_processed_events', 0);

        // Claim was released, so Stripe's retry succeeds once the fault clears.
        $fake->fail = false;

        $this->postRaw('/api/stripe/webhook', $signed['payload'], $signed['header'])
            ->assertOk();

        $user->refresh();
        $this->assertSame(100, $user->reveal_topup_credits);
        $this->assertDatabaseCount('stripe_processed_events', 1);
    }

    // ---- Payment verification (item o) -------------------------------------

    private function topUpEventWith(User $user, TopupPackage $package, string $eventId, ?string $priceId, ?int $amountCents, string $currency = 'usd'): array
    {
        $session = [
            'id' => 'cs_test_verify',
            'object' => 'checkout.session',
            'payment_status' => 'paid',
            'currency' => $currency,
            'metadata' => [
                'user_id' => (string) $user->id,
                'package_id' => (string) $package->id,
            ],
        ];

        if ($priceId !== null) {
            $session['line_items'] = ['data' => [['price' => ['id' => $priceId]]]];
        }
        if ($amountCents !== null) {
            $session['amount_subtotal'] = $amountCents;
        }

        return [
            'id' => $eventId,
            'object' => 'event',
            'type' => 'checkout.session.completed',
            'data' => ['object' => $session],
        ];
    }

    public function test_webhook_topup_with_mismatched_price_id_is_not_credited_and_dead_lettered(): void
    {
        $user = $this->makeUser();
        $package = $this->makeTopupPackage(); // price_reveal_100, $9.00

        $event = $this->topUpEventWith($user, $package, 'evt_mismatch_price', 'price_someone_else', 900);
        $signed = $this->signedPayload($event);

        $this->postRaw('/api/stripe/webhook', $signed['payload'], $signed['header'])->assertOk();

        $this->assertSame(0, $user->fresh()->reveal_topup_credits, 'mismatched price must not credit');
        $this->assertDatabaseCount('credit_transactions', 0);
        $this->assertDatabaseHas('payment_unfulfilled_events', [
            'provider' => 'stripe',
            'event_id' => 'evt_mismatch_price',
            'event_kind' => 'topup',
            'reason' => 'price_mismatch',
            'status' => 'pending',
        ]);
    }

    public function test_webhook_topup_with_mismatched_amount_is_not_credited_and_dead_lettered(): void
    {
        $user = $this->makeUser();
        $package = $this->makeTopupPackage(); // $9.00 = 900 cents

        $event = $this->topUpEventWith($user, $package, 'evt_mismatch_amount', 'price_reveal_100', 500);
        $signed = $this->signedPayload($event);

        $this->postRaw('/api/stripe/webhook', $signed['payload'], $signed['header'])->assertOk();

        $this->assertSame(0, $user->fresh()->reveal_topup_credits, 'mismatched amount must not credit');
        $this->assertDatabaseCount('credit_transactions', 0);
        $this->assertDatabaseHas('payment_unfulfilled_events', [
            'provider' => 'stripe',
            'event_id' => 'evt_mismatch_amount',
            'event_kind' => 'topup',
            'reason' => 'amount_mismatch',
        ]);
    }

    public function test_webhook_topup_with_matching_price_and_amount_credits_once(): void
    {
        $user = $this->makeUser();
        $package = $this->makeTopupPackage();

        $event = $this->topUpEventWith($user, $package, 'evt_match_both', 'price_reveal_100', 900);
        $signed = $this->signedPayload($event);

        $this->postRaw('/api/stripe/webhook', $signed['payload'], $signed['header'])->assertOk();

        $this->assertSame(100, $user->fresh()->reveal_topup_credits);
        $this->assertDatabaseCount('credit_transactions', 1);
        $this->assertDatabaseCount('payment_unfulfilled_events', 0);

        // Same event again: duplicate, still one credit.
        $this->postRaw('/api/stripe/webhook', $signed['payload'], $signed['header'])->assertOk();
        $this->assertSame(100, $user->fresh()->reveal_topup_credits);
        $this->assertDatabaseCount('credit_transactions', 1);
    }

    public function test_webhook_replayed_event_after_a_mismatch_stays_uncredited(): void
    {
        $user = $this->makeUser();
        $package = $this->makeTopupPackage();

        $event = $this->topUpEventWith($user, $package, 'evt_mismatch_replay', 'price_reveal_100', 500);
        $signed = $this->signedPayload($event);

        // First delivery: mismatch -> no credit, dead-lettered.
        $this->postRaw('/api/stripe/webhook', $signed['payload'], $signed['header'])->assertOk();
        $this->assertSame(0, $user->fresh()->reveal_topup_credits);

        // Replay of the same event: acknowledged as duplicate, still no credit.
        $this->postRaw('/api/stripe/webhook', $signed['payload'], $signed['header'])->assertOk();
        $this->assertSame(0, $user->fresh()->reveal_topup_credits);
        $this->assertDatabaseCount('credit_transactions', 0);
        $this->assertDatabaseCount('payment_unfulfilled_events', 1);
    }

    // ---- Hardening (item q) ------------------------------------------------

    private function fakeLineItemsClient(callable $resolver): object
    {
        $sessions = new class($resolver) {
            public function __construct(private $resolver) {}

            public function allLineItems($sessionId, $params = null)
            {
                $ids = ($this->resolver)($sessionId);
                $data = array_map(fn ($id) => (object) ['price' => (object) ['id' => $id]], (array) $ids);

                return (object) ['data' => $data];
            }
        };

        return (object) ['checkout' => (object) ['sessions' => $sessions]];
    }

    private function bindWebhookStripe(object $client): void
    {
        $this->app->bind(\App\Http\Controllers\Api\StripeWebhookController::class, function () use ($client) {
            return new \App\Http\Controllers\Api\StripeWebhookController(
                app(\App\Services\TopUpService::class),
                app(\App\Services\Payments\UnfulfilledPayments::class),
                $client,
            );
        });
    }

    public function test_webhook_line_items_lookup_failure_returns_5xx_and_the_retry_credits_once(): void
    {
        $user = $this->makeUser();
        $package = $this->makeTopupPackage();

        // No line_items on the event -> the controller must call the Stripe API.
        $event = $this->topUpEventWith($user, $package, 'evt_lookup_fail', null, 900);
        $signed = $this->signedPayload($event);

        $failLookup = true;
        $this->bindWebhookStripe($this->fakeLineItemsClient(function () use (&$failLookup) {
            if ($failLookup) {
                throw new \RuntimeException('stripe network error');
            }

            return ['price_reveal_100'];
        }));

        $this->postRaw('/api/stripe/webhook', $signed['payload'], $signed['header'])->assertStatus(500);

        $this->assertSame(0, $user->fresh()->reveal_topup_credits, 'lookup failure must not credit');
        $this->assertDatabaseCount('credit_transactions', 0);
        $this->assertDatabaseCount('payment_unfulfilled_events', 0);
        $this->assertDatabaseCount('stripe_processed_events', 0);

        // Stripe retries once the lookup works: credits exactly once.
        $failLookup = false;

        $this->postRaw('/api/stripe/webhook', $signed['payload'], $signed['header'])->assertOk();

        $this->assertSame(100, $user->fresh()->reveal_topup_credits);
        $this->assertDatabaseCount('credit_transactions', 1);
        $this->assertDatabaseCount('payment_unfulfilled_events', 0);
    }

    public function test_webhook_discounted_session_with_the_right_subtotal_still_credits(): void
    {
        $user = $this->makeUser();
        $package = $this->makeTopupPackage(); // $9.00 = 900 cents subtotal

        $event = $this->topUpEventWith($user, $package, 'evt_discounted', 'price_reveal_100', 900);
        $event['data']['object']['amount_total'] = 500; // coupon applied after subtotal
        $event['data']['object']['total_details'] = ['amount_discount' => 400];
        $signed = $this->signedPayload($event);

        $this->postRaw('/api/stripe/webhook', $signed['payload'], $signed['header'])->assertOk();

        $this->assertSame(100, $user->fresh()->reveal_topup_credits);
        $this->assertDatabaseCount('credit_transactions', 1);
        $this->assertDatabaseCount('payment_unfulfilled_events', 0);
    }

    public function test_webhook_wrong_currency_is_not_credited_and_dead_lettered(): void
    {
        $user = $this->makeUser();
        $package = $this->makeTopupPackage();

        $event = $this->topUpEventWith($user, $package, 'evt_wrong_currency', 'price_reveal_100', 900, 'eur');
        $signed = $this->signedPayload($event);

        $this->postRaw('/api/stripe/webhook', $signed['payload'], $signed['header'])->assertOk();

        $this->assertSame(0, $user->fresh()->reveal_topup_credits);
        $this->assertDatabaseCount('credit_transactions', 0);
        $this->assertDatabaseHas('payment_unfulfilled_events', [
            'provider' => 'stripe',
            'event_id' => 'evt_wrong_currency',
            'event_kind' => 'topup',
            'reason' => 'currency_mismatch',
        ]);
    }
}
