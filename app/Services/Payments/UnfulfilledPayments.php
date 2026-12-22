<?php

namespace App\Services\Payments;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Dead-letter + alert for payment events that could not be fulfilled.
 * Generic over providers; identifiers and metadata only.
 */
class UnfulfilledPayments
{
    /**
     * Record an unfulfilled event (idempotent on provider+event_id) and alert.
     * Returns true when a new row was written.
     */
    public function record(string $provider, string $eventId, string $eventKind, array $data): bool
    {
        $inserted = DB::table('payment_unfulfilled_events')->insertOrIgnore([
            'provider' => $provider,
            'event_id' => $eventId,
            'event_type' => $data['event_type'] ?? null,
            'event_kind' => $eventKind,
            'reference' => $data['reference'] ?? null,
            'metadata' => json_encode($data['metadata'] ?? []),
            'reason' => $data['reason'] ?? 'unknown',
            'status' => 'pending',
            'created_at' => now(),
            'updated_at' => now(),
        ]) === 1;

        if ($inserted) {
            $this->alert($provider, $eventId, $eventKind, $data);
        }

        return $inserted;
    }

    /**
     * E-mail the ops address (OPS_ALERT_EMAIL) when configured, otherwise log.
     * Never throws: an alert failure must not fail the webhook / IPN.
     */
    public function alert(string $provider, string $eventId, string $eventKind, array $data): void
    {
        $subject = "[Payment unfulfilled] {$provider} {$eventKind} " . ($data['reason'] ?? '');
        $body = json_encode([
            'provider' => $provider,
            'event_id' => $eventId,
            'event_kind' => $eventKind,
            'reference' => $data['reference'] ?? null,
            'reason' => $data['reason'] ?? null,
            'metadata' => $data['metadata'] ?? [],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

        $to = config('jvzoo.ops_email');

        if ($to) {
            try {
                Mail::raw($body, function ($message) use ($to, $subject) {
                    $message->to($to)->subject($subject);
                });

                return;
            } catch (\Throwable $e) {
                Log::error('payment alert mail failed', ['error' => $e->getMessage(), 'subject' => $subject]);
            }
        }

        Log::error($subject, ['body' => $body]);
    }
}
