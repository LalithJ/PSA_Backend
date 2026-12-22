<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Read-only inspection of stored JVZoo IPNs (jvzoo_ipn_events).
 *
 *   php artisan jvzoo:events                 recent events (receipt, type, product, status, amount, received)
 *   php artisan jvzoo:events --limit=200     more rows
 *   php artisan jvzoo:events --show=<key>    one full payload with ccustemail + cverify masked
 *
 * Never writes anything.
 */
class JvzooEventsCommand extends Command
{
    protected $signature = 'jvzoo:events
        {--limit=50 : how many recent events to list}
        {--show= : event_key to print in full (ccustemail + cverify masked)}';

    protected $description = 'List stored JVZoo IPN events (read-only) or show one payload with PII masked.';

    public function handle(): int
    {
        $show = trim((string) $this->option('show'));

        if ($show !== '') {
            return $this->showEvent($show);
        }

        $limit = max(1, min(500, (int) $this->option('limit')));

        $rows = DB::table('jvzoo_ipn_events')
            ->orderByDesc('id')
            ->limit($limit)
            ->get(['id', 'event_key', 'receipt', 'transaction_type', 'product_id', 'status', 'error', 'payload', 'created_at', 'processed_at']);

        if ($rows->isEmpty()) {
            $this->info('No stored JVZoo IPN events.');

            return self::SUCCESS;
        }

        $this->table(
            ['id', 'receipt', 'type', 'product', 'status', 'amount (as received)', 'received'],
            $rows->map(function ($row) {
                $payload = json_decode((string) $row->payload, true) ?: [];

                return [
                    $row->id,
                    $row->receipt,
                    $row->transaction_type,
                    $row->product_id,
                    $row->status . ($row->error ? ' (' . $row->error . ')' : ''),
                    $payload['ctransamount'] ?? '-',
                    (string) $row->created_at,
                ];
            })->all()
        );

        return self::SUCCESS;
    }

    private function showEvent(string $eventKey): int
    {
        $row = DB::table('jvzoo_ipn_events')->where('event_key', $eventKey)->first();

        if (! $row) {
            $this->error('No stored IPN for that event_key.');

            return self::FAILURE;
        }

        $payload = json_decode((string) $row->payload, true) ?: [];

        if (array_key_exists('ccustemail', $payload)) {
            $payload['ccustemail'] = $this->maskEmail((string) $payload['ccustemail']);
        }

        if (array_key_exists('cverify', $payload)) {
            $payload['cverify'] = '********';
        }

        $this->line('event_key:  ' . $row->event_key);
        $this->line('status:     ' . $row->status . ($row->error ? ' (' . $row->error . ')' : ''));
        $this->line('received:   ' . $row->created_at);
        $this->line('processed:  ' . ($row->processed_at ?? '-'));
        $this->line('payload (ccustemail + cverify masked):');
        $this->line(json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        return self::SUCCESS;
    }

    private function maskEmail(string $email): string
    {
        $email = trim($email);

        if ($email === '' || ! str_contains($email, '@')) {
            return $email === '' ? '' : '***';
        }

        [$local, $domain] = explode('@', $email, 2);

        return substr($local, 0, 1) . '***@' . $domain;
    }
}
