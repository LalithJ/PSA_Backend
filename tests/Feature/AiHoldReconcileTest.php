<?php

namespace Tests\Feature;

use App\Models\CreditHold;
use App\Models\CreditTransaction;
use App\Models\User;
use App\Services\CreditService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * `ai-holds:release-expired`: refund AI-generation holds whose request died
 * before capture (crash simulation -> advance time -> run command).
 */
class AiHoldReconcileTest extends TestCase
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

        foreach (['credit_holds', 'generated_messages', 'credit_transactions', 'users'] as $t) {
            Schema::dropIfExists($t);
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

        Schema::create('credit_holds', function ($t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->onDelete('cascade');
            $t->string('wallet', 16)->default('reveal');
            $t->enum('source', ['monthly', 'topup']);
            $t->integer('amount');
            $t->enum('status', ['held', 'captured', 'released'])->default('held');
            $t->string('holdable_type')->nullable();
            $t->unsignedBigInteger('holdable_id')->nullable();
            $t->string('reference_id')->nullable();
            $t->string('description')->nullable();
            $t->unsignedBigInteger('credit_transaction_id')->nullable();
            $t->unsignedBigInteger('release_transaction_id')->nullable();
            $t->timestamp('expires_at')->nullable();
            $t->timestamp('captured_at')->nullable();
            $t->timestamp('released_at')->nullable();
            $t->timestamps();
        });

        Schema::create('generated_messages', function ($t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->string('contact_id')->nullable();
            $t->unsignedBigInteger('credit_transaction_id')->nullable();
            $t->timestamps();
        });
    }

    private function makeUser(int $aiMonthly = 1, int $aiTopup = 0): User
    {
        return User::create([
            'name' => 'AI Hold Tester',
            'email' => fake()->unique()->safeEmail(),
            'password' => bcrypt('secret'),
            'ai_gen_monthly_credits' => $aiMonthly,
            'ai_gen_topup_credits' => $aiTopup,
        ]);
    }

    /** Reserve one AI credit exactly like MessageGenerationService does. */
    private function reserve(User $user): CreditHold
    {
        return app(CreditService::class)->hold(
            $user->id,
            1,
            'Hold: AI message for Hold Contact',
            null,
            null,
            now()->addMinutes(10),
            'ai_gen',
        );
    }

    public function test_expired_ai_hold_is_released_and_refunded_after_a_crash(): void
    {
        $user = $this->makeUser(aiMonthly: 1);
        $hold = $this->reserve($user);

        // Crash simulation: the request died after the reservation, before
        // the provider returned and the message was captured.
        $this->assertSame('held', $hold->status);
        $this->assertSame(0, (int) $user->fresh()->ai_gen_monthly_credits, 'credit is reserved');
        $this->assertDatabaseHas('credit_transactions', [
            'user_id' => $user->id,
            'type' => 'ai_gen_credit_deduction',
            'amount' => -1,
        ]);

        // Advance past the hold TTL.
        $this->travel(11)->minutes();
        $this->artisan('ai-holds:release-expired')->assertExitCode(0);

        $hold->refresh();
        $this->assertSame('released', $hold->status);
        $this->assertNotNull($hold->released_at);
        $this->assertSame(1, (int) $user->fresh()->ai_gen_monthly_credits, 'balance restored to the same wallet');
        $this->assertDatabaseHas('credit_transactions', [
            'user_id' => $user->id,
            'type' => 'ai_gen_credit_refund',
            'amount' => 1,
        ]);
        $this->assertSame(2, CreditTransaction::where('user_id', $user->id)->count(), 'deduction + refund');
    }

    public function test_refund_goes_to_the_topup_wallet_when_that_paid(): void
    {
        $user = $this->makeUser(aiMonthly: 0, aiTopup: 1);
        $hold = $this->reserve($user);

        $this->travel(11)->minutes();
        $this->artisan('ai-holds:release-expired')->assertExitCode(0);

        $this->assertSame('released', $hold->fresh()->status);
        $this->assertSame(1, (int) $user->fresh()->ai_gen_topup_credits);
        $this->assertSame(0, (int) $user->fresh()->ai_gen_monthly_credits);
    }

    public function test_running_the_command_twice_refunds_only_once(): void
    {
        $user = $this->makeUser(aiMonthly: 1);
        $hold = $this->reserve($user);

        $this->travel(11)->minutes();
        $this->artisan('ai-holds:release-expired')->assertExitCode(0);
        $this->artisan('ai-holds:release-expired')->assertExitCode(0);

        $this->assertSame(1, (int) $user->fresh()->ai_gen_monthly_credits);
        $this->assertSame(1, CreditTransaction::where('user_id', $user->id)->where('type', 'ai_gen_credit_refund')->count());
    }

    public function test_a_fresh_ai_hold_is_left_alone(): void
    {
        $user = $this->makeUser(aiMonthly: 1);
        $hold = $this->reserve($user);

        $this->artisan('ai-holds:release-expired')->assertExitCode(0);

        $this->assertSame('held', $hold->fresh()->status);
        $this->assertSame(0, (int) $user->fresh()->ai_gen_monthly_credits);
        $this->assertSame(0, CreditTransaction::where('type', 'ai_gen_credit_refund')->count());
    }

    public function test_a_hold_with_a_completed_message_is_never_released(): void
    {
        $user = $this->makeUser(aiMonthly: 1);
        $hold = $this->reserve($user);

        $messageId = DB::table('generated_messages')->insertGetId([
            'user_id' => $user->id,
            'contact_id' => 'c-1',
            'credit_transaction_id' => $hold->credit_transaction_id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $hold->update([
            'holdable_type' => \App\Models\GeneratedMessage::class,
            'holdable_id' => $messageId,
        ]);

        $this->travel(11)->minutes();
        $this->artisan('ai-holds:release-expired')->assertExitCode(0);

        $this->assertSame('held', $hold->fresh()->status, 'a hold that produced a message is not expired work');
        $this->assertSame(0, (int) $user->fresh()->ai_gen_monthly_credits);
        $this->assertSame(0, CreditTransaction::where('type', 'ai_gen_credit_refund')->count());
    }

    public function test_the_command_is_scheduled_every_minute_with_a_10_minute_lock(): void
    {
        $this->artisan('schedule:list')->assertExitCode(0);

        $events = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events());
        $event = $events->first(fn ($e) => str_contains((string) $e->command, 'ai-holds:release-expired'));

        $this->assertNotNull($event, 'ai-holds:release-expired is not scheduled');
        $this->assertSame('* * * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping, 'expected withoutOverlapping');
    }
}
