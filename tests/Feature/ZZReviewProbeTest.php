<?php
// REVIEW PROBES (regression tests for the P1-P8 review findings).
// Each test asserts the behaviour a correct implementation MUST have.
//
// Differences from the reviewer's original probe file (both environment-only):
//  - P5: the "concurrent" insert uses a second PDO connection to the SAME MySQL
//    test DB (the original used a hard-coded sqlite path, which does not exist
//    on Windows and would not touch the MySQL users table anyway).
//  - P8: the original asserted on stripe-php's library behaviour (the library
//    computes the HMAC with an empty key, which we cannot change in vendor/).
//    This version asserts the APP behaviour: with an empty secret the endpoint
//    refuses the forged event with 500 instead of accepting it.
namespace Tests\Feature;

use App\Models\User;
use App\Services\Subscriptions\SubscriptionGate;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Artisan;

class ZZReviewProbeTest extends JvzooIpnTest
{
    private function sig(array $f): array
    {
        $k = array_values(array_filter(array_keys($f), fn ($x) => $x !== 'cverify')); sort($k);
        $pop = ''; foreach ($k as $x) { $pop .= $f[$x] . '|'; }
        $f['cverify'] = strtoupper(substr(sha1($pop . 'test_jvzipn_secret'), 0, 8));
        return $f;
    }
    private function pl(array $o = []): array
    {
        return $this->sig(array_merge([
            'ccustname' => 'Jane Buyer', 'ccustemail' => 'jane@example.com', 'cproditem' => '111',
            'cprodtype' => 'RECURRING', 'ctransaction' => 'SALE', 'ctransamount' => '300',
            'ctransreceipt' => 'RCPT-1', 'ctranstime' => '1700000000', 'ctransvendor' => 'v',
            'cupsellreceipt' => '', 'cvendthru' => '',
        ], $o));
    }
    private function ipn(array $f) { return $this->post('/api/jvzoo/ipn', $f, ['Accept' => 'application/json']); }

    public function test_P1_valid_ipn_with_trailing_space_in_a_field_is_accepted(): void
    {
        $this->ipn($this->pl(['ccustname' => 'Jane Buyer ']))->assertOk();
        $this->assertDatabaseCount('users', 1);
    }

    public function test_P2_event_stuck_in_received_is_reprocessed_on_jvzoo_retry(): void
    {
        $f = $this->pl();
        // Simulate a crash after persist: row exists as "received", no account.
        DB::table('jvzoo_ipn_events')->insert([
            'event_key' => hash('sha256', 'RCPT-1|SALE|1700000000'), 'receipt' => 'RCPT-1',
            'transaction_type' => 'SALE', 'product_id' => '111', 'status' => 'received',
            'payload' => json_encode($f), 'created_at' => now()->subHour(), 'updated_at' => now()->subHour(),
        ]);
        $this->ipn($f)->assertOk();
        $this->assertDatabaseCount('users', 1);
    }

    public function test_P3_replay_that_cannot_fulfil_stays_pending(): void
    {
        $this->ipn($this->pl(['cproditem' => '999']))->assertOk(); // unknown product -> dead-letter
        $row = DB::table('payment_unfulfilled_events')->first();
        $this->assertSame('pending', $row->status);

        Artisan::call('payments:unfulfilled', ['--replay' => 'jvzoo:' . $row->event_id, '--confirm' => true]);

        $this->assertDatabaseCount('users', 0); // still nothing created
        $this->assertSame('pending', DB::table('payment_unfulfilled_events')->first()->status,
            'replay of an unfulfillable event must stay pending');
    }

    public function test_P4_rebilling_trial_configured_like_the_commented_example_locks_user_out(): void
    {
        // Config example in config/jvzoo.php: trial row has renewal_days => null, grace 0.
        config(['jvzoo.products.333' => ['plan' => 'starter', 'initial_days' => 7, 'renewal_days' => null, 'grace_days' => 0]]);
        $this->ipn($this->pl(['cproditem' => '333']))->assertOk();
        $this->ipn($this->pl(['cproditem' => '333', 'ctransaction' => 'BILL', 'ctranstime' => '1700600000']))->assertOk();
        $this->travel(8)->days();
        $u = User::where('email', 'jane@example.com')->first();
        $this->assertFalse(app(SubscriptionGate::class)->isExpired($u), 'paying rebill customer is locked out on day 8');
    }

    public function test_P5_concurrent_account_creation_does_not_lose_the_sale(): void
    {
        $plans = DB::table('subscription_plans')->pluck('id', 'slug');
        $cfg = config('database.connections.mysql');

        User::creating(function ($u) use ($plans, $cfg) {
            static $done = false;
            if ($done) {
                return;
            }
            $done = true; // a concurrent request commits the same buyer first (own connection)
            $pdo = new \PDO(
                "mysql:host={$cfg['host']};port={$cfg['port']};dbname={$cfg['database']}",
                $cfg['username'],
                $cfg['password'],
            );
            $st = $pdo->prepare('insert into users (email,password,first_name,subscription_plan_id,subscription_product_id,subscription_expires_at,created_at,updated_at) values (?,?,?,?,?,?,?,?)');
            $st->execute([$u->email, 'x', 'J', $plans['starter'], '111', now()->addDays(7)->toDateTimeString(), now()->toDateTimeString(), now()->toDateTimeString()]);
        });

        try {
            $this->ipn($this->pl(['cproditem' => '222', 'ctransreceipt' => 'PRO-1']))->assertOk();
        } finally {
            User::flushEventListeners();
        }

        $u = User::where('email', 'jane@example.com')->first();
        $this->assertSame('pro', $u->plan->slug, 'Pro buyer ended up on Starter');
    }

    public function test_P7_buyer_supplied_cvendthru_cannot_touch_another_users_account(): void
    {
        $this->ipn($this->pl(['ccustemail' => 'victim@example.com', 'ctransreceipt' => 'V-1']))->assertOk();
        $victim = User::where('email', 'victim@example.com')->first();
        $victim->update(['suspended_at' => now()]); // e.g. refunded
        $this->ipn($this->pl(['ccustemail' => 'attacker@example.com', 'ctransreceipt' => 'A-1',
            'ctranstime' => '1700000500', 'cvendthru' => (string) $victim->id]))->assertOk();
        $this->assertNotNull($victim->fresh()->suspended_at, "attacker's purchase un-suspended someone else's account");
    }

    public function test_P8_stripe_webhook_refuses_when_the_secret_is_empty(): void
    {
        config(['cashier.webhook.secret' => '']);

        $payload = '{"id":"evt_x","object":"event","type":"checkout.session.completed"}';
        $t = time();
        // What stripe-php computes with an empty key — the forged signature that
        // would be ACCEPTED if the controller passed an empty secret through.
        $sig = hash_hmac('sha256', "{$t}.{$payload}", '');

        $this->call('POST', '/api/stripe/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_STRIPE_SIGNATURE' => "t={$t},v1={$sig}",
        ], $payload)->assertStatus(500);
    }
}
