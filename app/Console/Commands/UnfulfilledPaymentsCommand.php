<?php

namespace App\Console\Commands;

use App\Services\Jvzoo\JvzooIpnProcessor;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * List payment events that could not be fulfilled (payment_unfulfilled_events)
 * and replay a stored JVZoo IPN after the underlying data problem is fixed.
 *
 * Replay is exactly-once: the dead-letter row is locked and flipped
 * pending -> replayed inside the same transaction as the processing.
 */
class UnfulfilledPaymentsCommand extends Command
{
    protected $signature = 'payments:unfulfilled
        {--replay= : provider:event_id to replay (dry-run unless --confirm)}
        {--confirm : actually replay}';

    protected $description = 'List (and optionally replay) payment events that could not be fulfilled.';

    public function handle(JvzooIpnProcessor $processor): int
    {
        $replay = $this->option('replay');

        if ($replay) {
            return $this->replay((string) $replay, (bool) $this->option('confirm'), $processor);
        }

        $rows = DB::table('payment_unfulfilled_events')
            ->orderByDesc('id')
            ->limit(100)
            ->get(['id', 'provider', 'event_id', 'event_kind', 'reason', 'status', 'created_at']);

        if ($rows->isEmpty()) {
            $this->info('No unfulfilled payment events.');

            return self::SUCCESS;
        }

        $this->table(
            ['id', 'provider', 'event_id', 'kind', 'reason', 'status', 'created_at'],
            $rows->map(fn ($r) => [$r->id, $r->provider, $r->event_id, $r->event_kind, $r->reason, $r->status, $r->created_at])->all()
        );

        return self::SUCCESS;
    }

    private function replay(string $spec, bool $confirm, JvzooIpnProcessor $processor): int
    {
        [$provider, $eventId] = array_pad(explode(':', $spec, 2), 2, '');

        if ($provider !== 'jvzoo') {
            $this->error("Replay for provider '{$provider}' is not available yet (Stripe top-up replay lands with F6).");

            return self::FAILURE;
        }

        $row = DB::table('payment_unfulfilled_events')
            ->where('provider', 'jvzoo')
            ->where('event_id', $eventId)
            ->first();

        if (! $row) {
            $this->error('No dead-letter row for that event.');

            return self::FAILURE;
        }

        if ($row->status !== 'pending') {
            $this->info("Already {$row->status} — nothing to do.");

            return self::SUCCESS;
        }

        $event = DB::table('jvzoo_ipn_events')->where('event_key', $eventId)->first();

        if (! $event) {
            $this->error('Stored payload not found for that event.');

            return self::FAILURE;
        }

        $payload = json_decode((string) $event->payload, true) ?: [];

        if (! $confirm) {
            $this->info('[dry-run] would replay: ' . json_encode([
                'event_id' => $eventId,
                'reason' => $row->reason,
                'type' => $payload['ctransaction'] ?? null,
                'product_id' => $payload['cproditem'] ?? null,
                'email' => $payload['ccustemail'] ?? null,
            ]));
            $this->line('Re-run with --confirm to replay.');

            return self::SUCCESS;
        }

        $status = DB::transaction(function () use ($row, $eventId, $payload, $processor) {
            $locked = DB::table('payment_unfulfilled_events')->where('id', $row->id)->lockForUpdate()->first();

            if (! $locked || $locked->status !== 'pending') {
                return 'skipped';
            }

            DB::table('payment_unfulfilled_events')->where('id', $row->id)->update([
                'status' => 'replayed',
                'replayed_at' => now(),
                'updated_at' => now(),
            ]);

            return $processor->process($payload, $eventId);
        });

        $this->info("Replay outcome: {$status}");

        return self::SUCCESS;
    }
}
