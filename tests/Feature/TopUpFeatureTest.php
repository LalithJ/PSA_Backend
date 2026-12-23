<?php

namespace Tests\Feature;

use App\Models\TopupPackage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class TopUpFeatureTest extends TestCase
{
    use RefreshDatabase {
        refreshDatabase as protected baseRefresh;
    }

    protected function refreshDatabase(): void
    {
        // no-op: schema is created in setUp()
    }

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['credit_transactions', 'topup_packages', 'personal_access_tokens', 'users'] as $table) {
            Schema::dropIfExists($table);
        }

        Schema::create('users', function ($t) {
            $t->id();
            $t->string('name')->nullable();
            $t->string('email')->unique();
            $t->string('password');
            $t->integer('reveal_monthly_credits')->default(0);
            $t->integer('reveal_topup_credits')->default(0);
            $t->integer('ai_gen_monthly_credits')->default(0);
            $t->integer('ai_gen_topup_credits')->default(0);
            $t->timestamp('ai_gen_last_reset_at')->nullable();
            $t->timestamp('subscription_expires_at')->nullable();
            $t->timestamps();
        });

        Schema::create('credit_transactions', function ($t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->onDelete('cascade');
            $t->integer('amount');
            $t->string('type');
            $t->string('description')->nullable();
            $t->string('reference_id')->nullable();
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
    }

    private function makeUser(?string $email = null): User
    {
        return User::create([
            'name' => 'Tester',
            'email' => $email ?? fake()->unique()->safeEmail(),
            'password' => bcrypt('secret'),
            'reveal_monthly_credits' => 3,
            'reveal_topup_credits' => 0,
            'ai_gen_monthly_credits' => 3,
            'ai_gen_topup_credits' => 0,
        ]);
    }

    private function makePackage(string $wallet, int $credits, bool $active = true, bool $paymentGatewayRequired = false): TopupPackage
    {
        return TopupPackage::create([
            'name' => "{$wallet} pack {$credits}",
            'credits' => $credits,
            'wallet' => $wallet,
            'price' => 10.00,
            'payment_gateway_required' => $paymentGatewayRequired,
            'is_active' => $active,
        ]);
    }

    private function authHeaders(User $user): array
    {
        return [
            'Authorization' => 'Bearer ' . $user->createToken('test')->plainTextToken,
            'Accept' => 'application/json',
        ];
    }

    // ---- list packages -----------------------------------------------------

    /**
     * Default (item m.2): a package without payment_gateway_required must NOT
     * credit a regular user - direct-add is refused with 422 and no ledger row.
     */
    public function test_direct_purchase_is_refused_by_default_and_adds_no_credits(): void
    {
        $user = $this->makeUser();
        $package = $this->makePackage('reveal', 50);

        $this->postJson('/api/topup/purchase', ['package_id' => $package->id], $this->authHeaders($user))
            ->assertStatus(422)
            ->assertJsonPath('message', 'Direct top-up purchases are disabled.');

        $this->assertSame(0, $user->fresh()->reveal_topup_credits);
        $this->assertDatabaseCount('credit_transactions', 0);
    }

    public function test_direct_purchase_is_allowed_for_an_admin(): void
    {
        config(['auth.admin_emails' => ['admin@example.com']]);
        $user = $this->makeUser('admin@example.com');
        $package = $this->makePackage('reveal', 50);

        $this->postJson('/api/topup/purchase', ['package_id' => $package->id], $this->authHeaders($user))
            ->assertStatus(201)
            ->assertJsonPath('topup.applied', true);

        $this->assertSame(50, $user->fresh()->reveal_topup_credits);
        $this->assertDatabaseHas('credit_transactions', [
            'user_id' => $user->id,
            'type' => 'reveal_topup_credit',
            'amount' => 50,
        ]);
    }

    public function test_direct_purchase_is_allowed_when_the_config_flag_is_on(): void
    {
        config(['topup.allow_direct_add' => true]);
        $user = $this->makeUser();
        $package = $this->makePackage('reveal', 50);

        $this->postJson('/api/topup/purchase', ['package_id' => $package->id], $this->authHeaders($user))
            ->assertStatus(201)
            ->assertJsonPath('topup.applied', true);

        $this->assertSame(50, $user->fresh()->reveal_topup_credits);
    }

    public function test_stripe_api_error_returns_clear_502_without_stack_or_secrets(): void
    {
        $user = $this->makeUser();
        $package = $this->makePackage('reveal', 50, true, true);
        $package->update(['stripe_price_id' => 'price_reveal_50']);

        $this->app->instance(\Stripe\StripeClient::class, new class {
            public object $checkout;

            public function __construct()
            {
                $this->checkout = new class {
                    public object $sessions;

                    public function __construct()
                    {
                        $this->sessions = new class {
                            public function create(array $params)
                            {
                                throw \Stripe\Exception\ApiConnectionException::factory('Stripe network down', 500, null, null, null, 'api_error');
                            }
                        };
                    }
                };
            }
        });

        $response = $this->postJson('/api/topup/purchase', ['package_id' => $package->id], $this->authHeaders($user));

        $response->assertStatus(502)
            ->assertJsonPath('message', 'Payment provider error. Please try again later.');

        $body = $response->getContent();
        $this->assertStringNotContainsString('trace', $body);
        $this->assertStringNotContainsString('ApiConnectionException', $body);
        $this->assertStringNotContainsString('sk_', $body);

        $this->assertSame(0, $user->fresh()->reveal_topup_credits);
        $this->assertDatabaseCount('credit_transactions', 0);
    }

    public function test_direct_add_flag_defaults_to_false(): void
    {
        $this->assertFalse((bool) config('topup.allow_direct_add', false));
    }

    /**
     * The session-id ledger guard only applies when a reference is passed; a
     * direct purchase passes none, so repeat purchases of the same package
     * (and a second user's first purchase) must still credit when direct-add
     * is explicitly enabled.
     */
    public function test_repeat_direct_purchases_of_the_same_package_each_credit(): void
    {
        config(['topup.allow_direct_add' => true]);
        $user = $this->makeUser();
        $package = $this->makePackage('reveal', 50);

        $this->postJson('/api/topup/purchase', ['package_id' => $package->id], $this->authHeaders($user))
            ->assertStatus(201);
        $this->postJson('/api/topup/purchase', ['package_id' => $package->id], $this->authHeaders($user))
            ->assertStatus(201);

        $this->assertSame(100, $user->fresh()->reveal_topup_credits);
        $this->assertDatabaseCount('credit_transactions', 2);
    }

    public function test_two_users_can_each_buy_the_same_package(): void
    {
        config(['topup.allow_direct_add' => true]);
        $first = $this->makeUser();
        $second = $this->makeUser();
        $package = $this->makePackage('reveal', 50);

        $this->postJson('/api/topup/purchase', ['package_id' => $package->id], $this->authHeaders($first))
            ->assertStatus(201);

        // The Sanctum RequestGuard caches the resolved user within one test process.
        \Illuminate\Support\Facades\Auth::guard('sanctum')->forgetUser();

        $this->postJson('/api/topup/purchase', ['package_id' => $package->id], $this->authHeaders($second))
            ->assertStatus(201);

        $this->assertSame(50, $first->fresh()->reveal_topup_credits);
        $this->assertSame(50, $second->fresh()->reveal_topup_credits);
    }

    /**
     * Expiry gate: an expired subscription blocks top-up purchases.
     */
    public function test_expired_subscription_blocks_topup_purchase(): void
    {
        $user = $this->makeUser();
        $user->update(['subscription_expires_at' => now()->subDays(5)]);
        $package = $this->makePackage('reveal', 50);

        $this->postJson('/api/topup/purchase', ['package_id' => $package->id], $this->authHeaders($user))
            ->assertStatus(403)
            ->assertJsonPath('code', 'subscription_expired');

        $user->refresh();
        $this->assertSame(0, $user->reveal_topup_credits);
    }

    /**
     * N9: an unknown wallet must fail loudly instead of silently crediting the
     * reveal wallet.
     */
    public function test_unknown_wallet_throws_instead_of_crediting_reveal(): void
    {
        $user = $this->makeUser();
        $package = $this->makePackage('ai', 50);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown top-up wallet: ai');

        (new \App\Services\TopUpService())->applyTopUp($user->id, $package);
    }

    public function test_transaction_type_throws_for_unknown_wallet(): void
    {
        $package = $this->makePackage('ai', 50);

        $this->expectException(\InvalidArgumentException::class);

        $package->transactionType();
    }

    public function test_packages_lists_all_wallets(): void
    {
        $reveal = $this->makePackage('reveal', 100);
        $ai = $this->makePackage('ai_gen', 600);
        $user = $this->makeUser();

        $this->getJson('/api/topup-packages', $this->authHeaders($user))
            ->assertOk()
            ->assertJsonCount(2, 'packages')
            ->assertJsonPath('packages.0.id', $reveal->id)
            ->assertJsonPath('packages.1.wallet', 'ai_gen');
    }

    public function test_packages_filters_by_wallet(): void
    {
        $this->makePackage('reveal', 100);
        $this->makePackage('ai_gen', 600);
        $user = $this->makeUser();

        $this->getJson('/api/topup-packages?wallet=ai_gen', $this->authHeaders($user))
            ->assertOk()
            ->assertJsonCount(1, 'packages')
            ->assertJsonPath('packages.0.wallet', 'ai_gen');
    }

    // ---- reveal top-up -----------------------------------------------------

    public function test_reveal_topup_adds_to_topup_credits_and_records_reveal_topup(): void
    {
        config(['topup.allow_direct_add' => true]);
        $user = $this->makeUser();
        $package = $this->makePackage('reveal', 50);

        $this->postJson('/api/topup/purchase', ['package_id' => $package->id], $this->authHeaders($user))
            ->assertStatus(201)
            ->assertJsonPath('topup.wallet', 'reveal')
            ->assertJsonPath('topup.credits_added', 50)
            ->assertJsonPath('topup.applied', true);

        $user->refresh();
        $this->assertSame(3, $user->reveal_monthly_credits, 'monthly credits untouched by top-up.');
        $this->assertSame(50, $user->reveal_topup_credits, 'reveal top-up added to reveal_topup_credits.');
        $this->assertSame(0, $user->ai_gen_topup_credits, 'AI-gen wallet untouched by reveal top-up.');

        $this->assertDatabaseHas('credit_transactions', [
            'user_id' => $user->id,
            'type' => 'reveal_topup_credit',
            'amount' => 50,
            'reference_id' => (string) $package->id,
        ]);
    }

    // ---- AI-gen top-up -----------------------------------------------------

    public function test_ai_gen_topup_adds_to_ai_gen_topup_and_records_ai_topup(): void
    {
        config(['topup.allow_direct_add' => true]);
        $user = $this->makeUser();
        $package = $this->makePackage('ai_gen', 200);

        $this->postJson('/api/topup/purchase', ['package_id' => $package->id], $this->authHeaders($user))
            ->assertStatus(201)
            ->assertJsonPath('topup.wallet', 'ai_gen')
            ->assertJsonPath('topup.credits_added', 200)
            ->assertJsonPath('topup.applied', true);

        $user->refresh();
        $this->assertSame(3, $user->ai_gen_monthly_credits, 'ai_gen_monthly_credits untouched by top-up.');
        $this->assertSame(200, $user->ai_gen_topup_credits, 'AI-gen top-up added to ai_gen_topup_credits.');
        $this->assertSame(0, $user->reveal_topup_credits, 'reveal wallet untouched by AI-gen top-up.');

        $this->assertDatabaseHas('credit_transactions', [
            'user_id' => $user->id,
            'type' => 'ai_gen_topup_credit',
            'amount' => 200,
            'reference_id' => (string) $package->id,
        ]);
    }

    // ---- invalid / inactive package ---------------------------------------

    public function test_purchase_invalid_package_returns_422_no_credit(): void
    {
        $user = $this->makeUser();

        $this->postJson('/api/topup/purchase', ['package_id' => 99999], $this->authHeaders($user))
            ->assertStatus(422);

        $user->refresh();
        $this->assertSame(0, $user->reveal_topup_credits);
        $this->assertSame(0, $user->ai_gen_topup_credits);
        $this->assertDatabaseCount('credit_transactions', 0);
    }

    /**
     * F3: an unknown-wallet package is a server-side data error; the HTTP
     * endpoint must answer 422, not 500 (InvalidArgumentException escaped the
     * RuntimeException catch).
     */
    public function test_purchase_unknown_wallet_package_returns_422_not_500(): void
    {
        config(['topup.allow_direct_add' => true]);
        $user = $this->makeUser();
        $package = $this->makePackage('ai', 50);

        $this->postJson('/api/topup/purchase', ['package_id' => $package->id], $this->authHeaders($user))
            ->assertStatus(422);

        $user->refresh();
        $this->assertSame(0, $user->reveal_topup_credits);
        $this->assertSame(0, $user->ai_gen_topup_credits);
        $this->assertDatabaseCount('credit_transactions', 0);
    }

    public function test_purchase_inactive_package_returns_422(): void
    {
        $user = $this->makeUser();
        $package = $this->makePackage('reveal', 50, false);

        $this->postJson('/api/topup/purchase', ['package_id' => $package->id], $this->authHeaders($user))
            ->assertStatus(422);

        $user->refresh();
        $this->assertSame(0, $user->reveal_topup_credits);
    }

    public function test_purchase_package_requiring_gateway_does_not_credit_and_marks_payment_required(): void
    {
        $user = $this->makeUser();
        $package = $this->makePackage('reveal', 50, true, true); // payment_gateway_required = true

        $this->postJson('/api/topup/purchase', ['package_id' => $package->id], $this->authHeaders($user))
            ->assertStatus(201)
            ->assertJsonPath('topup.wallet', 'reveal')
            ->assertJsonPath('topup.applied', false)
            ->assertJsonPath('topup.payment_required', true);

        $user->refresh();
        $this->assertSame(0, $user->reveal_topup_credits, 'No credits should be added until payment is confirmed.');
        $this->assertSame(0, $user->ai_gen_topup_credits);
        $this->assertDatabaseCount('credit_transactions', 0);
    }

    public function test_packages_expose_payment_gateway_required_flag(): void
    {
        $this->makePackage('ai_gen', 600, true, true);
        $user = $this->makeUser();

        $this->getJson('/api/topup-packages?wallet=ai_gen', $this->authHeaders($user))
            ->assertOk()
            ->assertJsonCount(1, 'packages')
            ->assertJsonPath('packages.0.payment_gateway_required', true);
    }

    /**
     * Verifies the wallet-scoped transaction-type vocabulary end-to-end:
     * a reveal top-up writes reveal_topup_credit, an AI top-up writes ai_gen_topup_credit,
     * they land in the correct wallets, and the User relations classify them
     * into the correct system without crossing wallets. Balances are preserved
     * exactly as before the naming change.
     */
    public function test_ledger_uses_wallet_scoped_types_and_relations_split_systems(): void
    {
        config(['topup.allow_direct_add' => true]);
        $user = $this->makeUser();
        $revealPack = $this->makePackage('reveal', 50);
        $aiPack = $this->makePackage('ai_gen', 200);

        $this->postJson('/api/topup/purchase', ['package_id' => $revealPack->id], $this->authHeaders($user))->assertStatus(201);
        $this->postJson('/api/topup/purchase', ['package_id' => $aiPack->id], $this->authHeaders($user))->assertStatus(201);

        $user->refresh();
        // Wallet balances: topups added to the correct wallet only.
        $this->assertSame(50, $user->reveal_topup_credits, 'Reveal wallet holds the reveal top-up.');
        $this->assertSame(200, $user->ai_gen_topup_credits, 'AI-gen wallet holds the AI top-up.');
        $this->assertSame(3, $user->reveal_monthly_credits, 'Monthly balances untouched by top-ups.');
        $this->assertSame(3, $user->ai_gen_monthly_credits, 'AI monthly balances untouched by top-ups.');

        // Ledger values use the wallet-scoped vocabulary.
        $this->assertTrue($user->revealCreditTransactions()->pluck('type')->contains('reveal_topup_credit'));
        $this->assertTrue($user->aiGenCreditTransactions()->pluck('type')->contains('ai_gen_topup_credit'));
        $this->assertFalse($user->aiGenCreditTransactions()->pluck('type')->contains('reveal_topup_credit'));
        $this->assertFalse($user->revealCreditTransactions()->pluck('type')->contains('ai_gen_topup_credit'));
        $this->assertSame(2, $user->creditTransactions()->count(), 'Two ledger rows, one per wallet.');
    }
}
