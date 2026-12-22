<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Jvzoo\JvzooIpnProcessor;
use App\Services\Jvzoo\JvzooVerifier;
use App\Services\Payments\UnfulfilledPayments;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

/**
 * JVZIPN v1 endpoint.
 *
 * Order: verify cverify -> persist the raw payload (unique event_key) -> 200
 * only after it is persisted -> process. A bad signature is 403; a persist
 * failure is 500 so JVZoo retries; a processing failure after persisting is
 * dead-lettered + alerted and still answered 200 (the payload is stored for
 * replay). Duplicates (same receipt+type+time) are 200 no-ops.
 */
class JvzooIpnController extends Controller
{
    public function __construct(
        private JvzooVerifier $verifier,
        private JvzooIpnProcessor $processor,
        private UnfulfilledPayments $unfulfilled,
    ) {
    }

    public function handle(Request $request): JsonResponse
    {
        // Never verify against an empty secret: refuse with a 5xx and alert so
        // JVZoo retries once the configuration is fixed.
        if (trim((string) config('jvzoo.ipn_secret')) === '') {
            Log::error('JVZoo IPN: JVZOO_IPN_SECRET is not configured; refusing to verify.');
            $this->unfulfilled->alert('jvzoo', 'ipn-config', 'ipn', ['reason' => 'missing_ipn_secret']);

            return response()->json(['message' => 'IPN not configured'], 500);
        }

        $payload = $request->all();

        // Throttle check BEFORE the hash work: an IP that already produced 30
        // failed signatures in the last hour is answered 429 without running
        // the verifier. The counter only increments on FAILED signatures, so a
        // legitimate JVZoo IP is unaffected by sporadic bad requests (it would
        // take 30 failed signatures from that IP within the hour).
        $key = 'jvzoo-ipn-bad:' . $request->ip();

        if (RateLimiter::tooManyAttempts($key, 30)) {
            return response()->json(['message' => 'Too many invalid requests'], 429);
        }

        if (! $this->verifier->verify($payload)) {
            // Failed signatures are rate-limited per IP; valid IPNs are not.
            RateLimiter::hit($key, 3600);
            $attempts = RateLimiter::attempts($key);

            if ($attempts === 5) {
                $this->unfulfilled->alert('jvzoo', 'bad-signature:' . $request->ip(), 'ipn', [
                    'reason' => 'repeated_bad_signatures',
                    'metadata' => ['ip' => $request->ip(), 'attempts' => $attempts],
                ]);
            }

            Log::warning('JVZoo IPN: invalid cverify', [
                'ip' => $request->ip(),
                'receipt' => $payload['ctransreceipt'] ?? null,
                'type' => $payload['ctransaction'] ?? null,
            ]);

            return response()->json(['message' => 'Invalid signature'], 403);
        }

        $eventKey = hash('sha256', implode('|', [
            (string) ($payload['ctransreceipt'] ?? ''),
            (string) ($payload['ctransaction'] ?? ''),
            (string) ($payload['ctranstime'] ?? ''),
        ]));

        try {
            $inserted = DB::table('jvzoo_ipn_events')->insertOrIgnore([
                'event_key' => $eventKey,
                'receipt' => $payload['ctransreceipt'] ?? null,
                'transaction_type' => $payload['ctransaction'] ?? null,
                'product_id' => $payload['cproditem'] ?? null,
                'status' => 'received',
                'payload' => json_encode($payload),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } catch (\Throwable $e) {
            report($e);

            return response()->json(['message' => 'Could not persist'], 500);
        }

        $reprocessed = false;

        if ($inserted === 1) {
            // New event: mark it `processing` so a crash mid-processing leaves a
            // row the stale-processing reclaim can pick up after 10 minutes.
            DB::table('jvzoo_ipn_events')->where('event_key', $eventKey)->update([
                'status' => 'processing',
                'updated_at' => now(),
            ]);
        } elseif (! $this->claimStaleEvent($eventKey, $payload)) {
            // Duplicate delivery of a fresh / terminal row — acknowledge only.
            return response()->json(['received' => true, 'duplicate' => true]);
        } else {
            $reprocessed = true;
        }

        // Strict payload shape, checked AFTER verification and persistence.
        // An unexpected shape is never processed: it is dead-lettered + alerted
        // and still answered 200 (the payload is stored for a later replay).
        $problem = $this->payloadProblem($payload);

        if ($problem !== null) {
            DB::table('jvzoo_ipn_events')->where('event_key', $eventKey)->update([
                'status' => 'invalid',
                'error' => $problem,
                'updated_at' => now(),
            ]);

            $this->unfulfilled->record('jvzoo', $eventKey, 'jvzoo_ipn', [
                'event_type' => $payload['ctransaction'] ?? null,
                'reference' => (string) ($payload['ctransreceipt'] ?? ''),
                'metadata' => ['product_id' => $payload['cproditem'] ?? null],
                'reason' => $problem,
            ]);

            return response()->json(['received' => true, 'invalid' => true]);
        }

        $this->alertUnexpectedValues($payload, $eventKey);

        $this->processAndRecord($payload, $eventKey);

        return response()->json($reprocessed
            ? ['received' => true, 'reprocessed' => true]
            : ['received' => true]);
    }

    /** Minutes a persisted row may stay `received` before a retry reprocesses it. */
    private const STALE_RECEIVED_MINUTES = 5;

    /** Minutes a `processing` row may sit without progress before it is reclaimed. */
    private const STALE_PROCESSING_MINUTES = 10;

    private const REQUIRED_FIELDS = [
        'ctransaction', 'cproditem', 'cprodtype', 'ctransreceipt',
        'ctransamount', 'ctranstime', 'ccustemail',
    ];

    private const TRANSACTION_TYPES = [
        'SALE', 'BILL', 'RFND', 'CGBK', 'INSF', 'CANCEL-REBILL', 'UNCANCEL-REBILL',
    ];

    private const EXPECTED_CPRODTYPES = ['RECURRING', 'ONE_TIME', 'ONE-TIME'];

    private const EXPECTED_PAYMENT_METHODS = ['paypal', 'creditcard', 'echeck', 'ccbill', 'stripe'];

    /**
     * Atomically reclaim a stale row (received > 5 min, or processing > 10 min).
     *
     * The conditional UPDATE is the lock: two concurrent retries both run it and
     * exactly one changes a row (status received/processing -> processing). The
     * loser sees 0 affected rows and answers as a duplicate.
     */
    private function claimStaleEvent(string $eventKey, array $payload): bool
    {
        $existing = DB::table('jvzoo_ipn_events')->where('event_key', $eventKey)->first();

        if (! $existing) {
            return false;
        }

        $now = now();

        $claimed = DB::table('jvzoo_ipn_events')
            ->where('event_key', $eventKey)
            ->where(function ($q) use ($now) {
                $q->where(function ($q2) use ($now) {
                    $q2->where('status', 'received')
                        ->where('updated_at', '<', $now->copy()->subMinutes(self::STALE_RECEIVED_MINUTES));
                })->orWhere(function ($q2) use ($now) {
                    $q2->where('status', 'processing')
                        ->where('updated_at', '<', $now->copy()->subMinutes(self::STALE_PROCESSING_MINUTES));
                });
            })
            ->update(['status' => 'processing', 'updated_at' => $now]);

        if ($claimed !== 1) {
            return false;
        }

        $wasProcessing = $existing->status === 'processing';
        $reason = $wasProcessing ? 'stale_processing_event' : 'stale_received_event';

        Log::warning('JVZoo IPN: reprocessing stale ' . ($wasProcessing ? 'processing' : 'received') . ' event', [
            'event_key' => $eventKey,
            'receipt' => $payload['ctransreceipt'] ?? null,
            'previous_updated_at' => (string) ($existing->updated_at ?? $existing->created_at),
        ]);

        $this->unfulfilled->alert('jvzoo', ($wasProcessing ? 'stale-processing:' : 'stale-received:') . $eventKey, 'ipn', [
            'event_type' => $payload['ctransaction'] ?? null,
            'reference' => (string) ($payload['ctransreceipt'] ?? ''),
            'reason' => $reason,
            'metadata' => ['previous_updated_at' => (string) ($existing->updated_at ?? $existing->created_at)],
        ]);

        return true;
    }

    /**
     * Strict payload shape (after cverify passed). Returns the first problem
     * reason, or null when the shape is valid.
     */
    private function payloadProblem(array $payload): ?string
    {
        foreach (self::REQUIRED_FIELDS as $field) {
            if (! array_key_exists($field, $payload) || $payload[$field] === null) {
                return 'missing_field:' . $field;
            }
        }

        if (! in_array(strtoupper(trim((string) $payload['ctransaction'])), self::TRANSACTION_TYPES, true)) {
            return 'invalid_transaction_type';
        }

        if (! ctype_digit((string) $payload['cproditem'])) {
            return 'invalid_product_id';
        }

        if (! is_numeric($payload['ctransamount'])) {
            return 'invalid_amount';
        }

        return null;
    }

    /**
     * Unexpected (but non-fatal) enum values are alerted, never rejected.
     */
    private function alertUnexpectedValues(array $payload, string $eventKey): void
    {
        $type = strtoupper(trim((string) ($payload['cprodtype'] ?? '')));

        if ($type !== '' && ! in_array($type, self::EXPECTED_CPRODTYPES, true)) {
            $this->unfulfilled->alert('jvzoo', $eventKey . ':cprodtype', 'jvzoo_ipn', [
                'event_type' => $payload['ctransaction'] ?? null,
                'reference' => (string) ($payload['ctransreceipt'] ?? ''),
                'reason' => 'unexpected_cprodtype',
                'metadata' => ['cprodtype' => $payload['cprodtype'], 'product_id' => $payload['cproditem'] ?? null],
            ]);
        }

        $method = strtolower(trim((string) ($payload['ctranspaymentmethod'] ?? '')));

        if ($method !== '' && ! in_array($method, self::EXPECTED_PAYMENT_METHODS, true)) {
            $this->unfulfilled->alert('jvzoo', $eventKey . ':ctranspaymentmethod', 'jvzoo_ipn', [
                'event_type' => $payload['ctransaction'] ?? null,
                'reference' => (string) ($payload['ctransreceipt'] ?? ''),
                'reason' => 'unexpected_ctranspaymentmethod',
                'metadata' => ['ctranspaymentmethod' => $payload['ctranspaymentmethod'], 'product_id' => $payload['cproditem'] ?? null],
            ]);
        }
    }

    /**
     * Process a persisted IPN and record the outcome on its row. A processing
     * exception is dead-lettered + alerted (the payload is stored for replay).
     */
    private function processAndRecord(array $payload, string $eventKey): void
    {
        try {
            $status = $this->processor->process($payload, $eventKey);

            DB::table('jvzoo_ipn_events')->where('event_key', $eventKey)->update([
                'status' => $status,
                'processed_at' => now(),
                'updated_at' => now(),
            ]);
        } catch (\Throwable $e) {
            report($e);

            DB::table('jvzoo_ipn_events')->where('event_key', $eventKey)->update([
                'status' => 'failed',
                'error' => substr($e->getMessage(), 0, 1000),
                'updated_at' => now(),
            ]);

            $this->unfulfilled->record('jvzoo', $eventKey, 'jvzoo_ipn', [
                'event_type' => $payload['ctransaction'] ?? null,
                'reference' => (string) ($payload['ctransreceipt'] ?? ''),
                'metadata' => ['product_id' => $payload['cproditem'] ?? null, 'email' => $payload['ccustemail'] ?? null],
                'reason' => 'processing_error',
            ]);
        }
    }
}
