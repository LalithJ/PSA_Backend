<?php

namespace App\Services\SearchJobs;

use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * PythonProviderServiceClient: Laravel's ONLY provider client (step 7a).
 *
 * Talks to the standalone Python provider service (psa_api_layer) over HTTP with
 * the shared internal token. It implements the SAME SearchProviderContract the
 * previous scraper-API client implemented, so SearchJobRunner / SearchJobService
 * are unchanged. It is deliberately THIN: it translates the service's wire shape
 * into the contract's expected shape and NO provider ordering/fallback lives here.
 *
 * Ownership (owner 2026-09-23):
 *   - Python owns provider order + fallback + all vendor I/O.
 *   - Laravel sends ONLY criteria; the SERVICE resolves its configured default order.
 *   - No OurScraperProvider chain, no provider manager, no api-order map in Laravel.
 *
 * Wire contract: psa_api_layer/docs/http_api_contract.md
 * Integration spec: docs/provider-service-integration.md
 *
 * Status translation (service -> contract `state`):
 *   pending|processing|awaiting -> 'processing'  (non-terminal; copy progress)
 *   completed                   -> 'completed'
 *   no_results                  -> 'completed'    (empty results; runner maps to no_results)
 *   failed|timed_out            -> 'failed'
 *
 * A per-provider safety timeout protects Laravel from a hung service; it is NOT a
 * retry (Laravel only reacts to the service's terminal states).
 */
class PythonProviderServiceClient implements SearchProviderContract
{
    protected string $baseUrl;
    protected string $token;
    protected int $timeout;

    public function __construct(?string $service = null)
    {
        // Dedicated provider-service config keys (kept separate from the scraper
        // keys so the old client/config remains intact for rollback).
        $this->baseUrl = (string) (config('searchjobs.provider_service_base_url')
            ?: 'http://127.0.0.1:9900');
        $this->token = (string) (config('searchjobs.provider_service_token')
            ?: config('searchjobs.token') ?: '');
        $this->timeout = (int) (config('searchjobs.provider_service_timeout')
            ?: config('searchjobs.timeout') ?: 15);
        if (! empty($service)) {
            $this->baseUrl = rtrim($service, '/');
        }
    }

    protected function client()
    {
        return Http::timeout($this->timeout)
            ->acceptJson()
            ->withToken($this->token); // Authorization: Bearer <token>
    }

    /**
     * Start a search. Sends ONLY criteria: the service owns provider order.
     * Returns the service's raw body; the caller reads `job_uuid`.
     */
    public function start(array $criteria, string $idempotencyKey): array
    {
        $resp = $this->client()->post(
            $this->baseUrl . '/internal/jobs',
            ['criteria' => $criteria]   // NO api_order, NO user_roll (service-owned)
        );

        if ($resp->failed()) {
            throw new RuntimeException(
                'PythonProviderServiceClient start failed: ' . $resp->status() . ' ' . $resp->body()
            );
        }

        $data = $resp->json() ?? [];
        // The contract's start() yields a provider reference. The service names it
        // `job_uuid`; expose it ALSO as `providerReference` so SearchJobService
        // (provider-agnostic) stores it in search_provider_attempts.provider_reference.
        if (! isset($data['providerReference']) && isset($data['job_uuid'])) {
            $data['providerReference'] = $data['job_uuid'];
        }

        return $data;
    }

    /**
     * Status, translated into the contract's `state` vocabulary.
     */
    public function status(string $providerReference): array
    {
        $resp = $this->client()->get(
            $this->baseUrl . '/internal/jobs/' . rawurlencode($providerReference)
        );
        if ($resp->status() === 404) {
            throw new ProviderJobNotFoundException(
                'Python provider job not found: ' . $providerReference
            );
        }
        if ($resp->failed()) {
            throw new RuntimeException('PythonProviderServiceClient status failed: ' . $resp->status());
        }

        $data = $resp->json() ?? [];
        $serviceStatus = $data['status'] ?? 'pending';

        return array_merge($data, [
            'state' => $this->mapState((string) $serviceStatus),
            // `progress` may be an object on the wire; the runner casts to int.
            'progress' => $this->extractProgress($data),
            'error' => $data['error'] ?? null,
        ]);
    }

    /**
     * Fetch promoted records for a completed job.
     *
     * Returns array of ['recordId','identityKey','promoted_data'] as the contract
     * promises. `no_results` -> empty. A 409 not_ready is RETRYABLE and throws
     * ProviderResultsNotReadyException so the runner leaves the job running
     * (returning [] here would finalize it as no_results and poison the result).
     */
    public function results(string $providerReference): array
    {
        $resp = $this->client()->get(
            $this->baseUrl . '/internal/jobs/' . rawurlencode($providerReference) . '/results'
        );

        // 409 not_ready (race): the service is still materialising results.
        // Retryable - the runner keeps the job running and polls again.
        if ($resp->status() === 409) {
            throw new ProviderResultsNotReadyException(
                'Python provider results not ready (409): ' . $providerReference
            );
        }
        // 404: the provider job is gone (vanished between status and results).
        // MIRRORS status(): a definitive, TERMINAL failure - NOT a transient that
        // leaves the job running. Raise the typed exception the runner maps to failed.
        if ($resp->status() === 404) {
            throw new ProviderJobNotFoundException(
                'Python provider job not found (results): ' . $providerReference
            );
        }
        if ($resp->failed()) {
            throw new RuntimeException('PythonProviderServiceClient results failed: ' . $resp->status());
        }

        $data = $resp->json() ?? [];

        return $data['records'] ?? [];
    }

    public function acknowledge(string $providerReference): array
    {
        $resp = $this->client()->post(
            $this->baseUrl . '/internal/jobs/' . rawurlencode($providerReference) . '/ack',
            []
        );
        if ($resp->failed()) {
            throw new RuntimeException('PythonProviderServiceClient acknowledge failed: ' . $resp->status());
        }

        return $resp->json() ?? [];
    }

    /**
     * Service status -> contract `state`.
     *
     * `no_results` maps to `completed` so the runner's proven empty-result path
     * (completed + results()==[] -> job no_results) is reused verbatim.
     */
    protected function mapState(string $status): string
    {
        return match ($status) {
            'completed' => 'completed',
            'no_results' => 'completed',
            'failed', 'timed_out' => 'failed',
            default => 'processing', // pending|processing|awaiting
        };
    }

    /**
     * The service returns a numeric top-level `percent` (derived from the job
     * status, 2026-10-15) plus a `progress` object ({phase, records...}). Prefer the
     * numeric `percent`; fall back to a percent inside the object; else 0.
     */
    protected function extractProgress(array $data): int
    {
        if (isset($data['percent']) && is_numeric($data['percent'])) {
            return (int) $data['percent'];
        }
        $p = $data['progress'] ?? null;
        if (is_int($p)) {
            return $p;
        }
        if (is_array($p)) {
            return (int) ($p['percent'] ?? $p['progress'] ?? 0);
        }
        return 0;
    }
}
