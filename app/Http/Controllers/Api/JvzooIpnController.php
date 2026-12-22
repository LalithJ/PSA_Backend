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

        if (! $this->verifier->verify($payload)) {
            // Failed signatures are rate-limited per IP; valid IPNs are not.
            $key = 'jvzoo-ipn-bad:' . $request->ip();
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

            if (RateLimiter::tooManyAttempts($key, 30)) {
                return response()->json(['message' => 'Too many invalid requests'], 429);
            }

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

        if ($inserted !== 1) {
            // Duplicate delivery. A row still `received` after a few minutes
            // means a previous delivery persisted the payload but died before
            // processing (crash / timeout): JVZoo's retry must reprocess it,
            // otherwise the purchase is lost forever. A fresh `received` row is
            // a concurrent retry — acknowledge as duplicate (P2).
            $existing = DB::table('jvzoo_ipn_events')->where('event_key', $eventKey)->first();
            $touchedAt = $existing ? \Illuminate\Support\Carbon::parse($existing->updated_at ?? $existing->created_at) : null;
            $stale = $existing
                && $existing->status === 'received'
                && $touchedAt
                && $touchedAt->lt(now()->subMinutes(self::STALE_RECEIVED_MINUTES));

            if (! $stale) {
                return response()->json(['received' => true, 'duplicate' => true]);
            }

            Log::warning('JVZoo IPN: reprocessing stale received event', [
                'event_key' => $eventKey,
                'receipt' => $payload['ctransreceipt'] ?? null,
                'received_at' => (string) $touchedAt,
            ]);
            $this->unfulfilled->alert('jvzoo', 'stale-received:' . $eventKey, 'ipn', [
                'event_type' => $payload['ctransaction'] ?? null,
                'reference' => (string) ($payload['ctransreceipt'] ?? ''),
                'reason' => 'stale_received_event',
                'metadata' => ['received_at' => (string) $touchedAt],
            ]);

            $this->processAndRecord($payload, $eventKey);

            return response()->json(['received' => true, 'reprocessed' => true]);
        }

        $this->processAndRecord($payload, $eventKey);

        return response()->json(['received' => true]);
    }

    /** Minutes a persisted row may stay `received` before a retry reprocesses it. */
    private const STALE_RECEIVED_MINUTES = 5;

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
