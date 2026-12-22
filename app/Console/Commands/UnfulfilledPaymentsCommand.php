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
        {--confirm : actually replay}
        {--user= : stripe replay override — user id when the dead-letter row lost it}
        {--package= : stripe replay override — top-up package id when the row lost it}';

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

        if (! in_array($provider, ['jvzoo', 'stripe'], true)) {
            $this->error("Unknown provider '{$provider}' (expected jvzoo or stripe).");

            return self::FAILURE;
        }

        $row = DB::table('payment_unfulfilled_events')
            ->where('provider', $provider)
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

        return $provider === 'jvzoo'
            ? $this->replayJvzoo($row, $eventId, $confirm, $processor)
            : $this->replayStripe($row, $eventId, $confirm, $this->option('user'), $this->option('package'));
    }

    private function replayJvzoo(object $row, string $eventId, bool $confirm, JvzooIpnProcessor $processor): int
    {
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

            $outcome = $processor->process($payload, $eventId);

            // Only a fulfilled replay closes the dead-letter row. `ignored` /
            // `unknown_product` / `unknown_plan` / `unfulfilled` mean nothing
            // was delivered, so the row stays pending for a later retry (P3).
            if ($outcome === 'processed') {
                DB::table('payment_unfulfilled_events')->where('id', $row->id)->update([
                    'status' => 'replayed',
                    'replayed_at' => now(),
                    'updated_at' => now(),
                ]);

                // U6: keep the IPN row in sync with the replay so a later
                // JVZoo retry cannot treat it as a stale `received` row.
                DB::table('jvzoo_ipn_events')->where('event_key', $eventId)->update([
                    'status' => 'processed',
                    'processed_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            return $outcome;
        });

        $this->info("Replay outcome: {$status}");

        if ($status !== 'processed' && $status !== 'skipped') {
            $this->warn('The dead-letter row was left pending (nothing was fulfilled).');
        }

        return self::SUCCESS;
    }

    /**
     * Stripe top-up replay: exactly-once via the dead-letter row lock and a
     * ledger check on credit_transactions.reference_id = session id.
     */
    private function replayStripe(object $row, string $eventId, bool $confirm, ?string $userOption = null, ?string $packageOption = null): int
    {
        // U6: this replay path credits a TOP-UP package. A subscription
        // dead-letter row must not be replayed through it (it would credit a
        // top-up onto a plan event). Fail clearly and leave the row pending.
        if ((string) $row->event_kind !== 'topup') {
            $this->error("Refusing to replay event_kind '{$row->event_kind}': only topup rows are supported by stripe replay (row left pending).");

            return self::FAILURE;
        }

        $meta = json_decode((string) $row->metadata, true) ?: [];
        $sessionId = (string) ($row->reference ?? ($meta['session_id'] ?? ''));

        // Optional overrides: a missing_user / missing_package row has no usable
        // id in metadata, so the operator can supply it (validated below).
        if ($userOption !== null && $userOption !== '') {
            $userId = (int) $userOption;
            if (! \App\Models\User::find($userId)) {
                $this->error("User not found: {$userOption}. The dead-letter row was left pending.");

                return self::FAILURE;
            }
            $meta['user_id'] = $userId;
        }

        if ($packageOption !== null && $packageOption !== '') {
            $packageId = (int) $packageOption;
            if (! \App\Models\TopupPackage::find($packageId)) {
                $this->error("Top-up package not found: {$packageOption}. The dead-letter row was left pending.");

                return self::FAILURE;
            }
            $meta['package_id'] = $packageId;
        }

        if (! $confirm) {
            $this->info('[dry-run] would replay: ' . json_encode([
                'event_id' => $eventId,
                'reason' => $row->reason,
                'package_id' => $meta['package_id'] ?? null,
                'user_id' => $meta['user_id'] ?? null,
                'session_id' => $sessionId,
            ]));
            $this->line('Re-run with --confirm to replay.');

            return self::SUCCESS;
        }

        $outcome = DB::transaction(function () use ($row, $meta, $sessionId) {
            $locked = DB::table('payment_unfulfilled_events')->where('id', $row->id)->lockForUpdate()->first();

            if (! $locked || $locked->status !== 'pending') {
                return 'skipped';
            }

            $package = \App\Models\TopupPackage::find((int) ($meta['package_id'] ?? 0));
            $userId = (int) ($meta['user_id'] ?? 0);

            if (! $package || ! $userId) {
                return 'still_missing_data';
            }

            if ($sessionId !== '' && DB::table('credit_transactions')->where('reference_id', $sessionId)->exists()) {
                DB::table('payment_unfulfilled_events')->where('id', $row->id)->update([
                    'status' => 'ignored',
                    'updated_at' => now(),
                ]);

                return 'already_fulfilled';
            }

            app(\App\Services\TopUpService::class)->applyTopUp($userId, $package, $sessionId !== '' ? $sessionId : null);

            DB::table('payment_unfulfilled_events')->where('id', $row->id)->update([
                'status' => 'replayed',
                'replayed_at' => now(),
                'updated_at' => now(),
            ]);

            return 'replayed';
        });

        $this->info("Replay outcome: {$outcome}");

        return self::SUCCESS;
    }
}
