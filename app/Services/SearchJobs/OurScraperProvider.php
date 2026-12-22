<?php

namespace App\Services\SearchJobs;

use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * OurScraperProvider: HTTP client to the standalone scraper API (Search-Jobs L4).
 *
 * This is Laravel's ONLY bridge to the scraper service (the no-direct-DB rule).
 * It talks /internal/* over HTTP with the shared internal token and mirrors the
 * scraper's native job-scoped JSON contract. It is a "remote" provider even for
 * our own infrastructure: no direct scraper-DB access, no scraper re-implementation.
 *
 * A per-provider safety timeout protects Laravel from a hung provider; it does
 * NOT constitute a scraper retry (Laravel only reacts to native terminal states).
 */
class OurScraperProvider implements SearchProviderContract
{
    protected string $baseUrl;
    protected string $token;
    protected int $timeout;

    public function __construct(?string $service = null)
    {
        // Defaults from config/searchjobs.php (local 127.0.0.1:9800 until L5).
        $this->baseUrl = (string) (config('searchjobs.base_url') ?: 'http://127.0.0.1:9800');
        $this->token = (string) (config('searchjobs.token') ?: '');
        $this->timeout = (int) (config('searchjobs.timeout') ?: 15);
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

    public function start(array $criteria, string $idempotencyKey): array
    {
        $resp = $this->client()->post(
            $this->baseUrl . '/internal/scraper-searches',
            [
                'criteria' => $criteria,
                'idempotencyKey' => $idempotencyKey,
                'user_roll' => 'user', // derived from authed account in L5; 'user' default
            ]
        );

        if ($resp->failed()) {
            throw new RuntimeException('OurScraperProvider start failed: ' . $resp->status() . ' ' . $resp->body());
        }

        return $resp->json();
    }

    public function status(string $providerReference): array
    {
        $resp = $this->client()->get(
            $this->baseUrl . '/internal/scraper-searches/' . rawurlencode($providerReference)
        );

        // P1: mirror PythonProviderServiceClient — a 404 is a terminal
        // "provider job not found", not a generic failure.
        if ($resp->status() === 404) {
            throw new ProviderJobNotFoundException('Provider job not found');
        }

        if ($resp->failed()) {
            throw new RuntimeException('OurScraperProvider status failed: ' . $resp->status());
        }
        return $resp->json();
    }

    public function results(string $providerReference): array
    {
        $resp = $this->client()->get(
            $this->baseUrl . '/internal/scraper-searches/' . rawurlencode($providerReference) . '/results'
        );

        if ($resp->status() === 404) {
            throw new ProviderJobNotFoundException('Provider job not found');
        }

        // P1: 409 (not ready yet) is an empty result set, matching
        // PythonProviderServiceClient (the runner keeps the job running).
        if ($resp->status() === 409) {
            return [];
        }

        if ($resp->failed()) {
            throw new RuntimeException('OurScraperProvider results failed: ' . $resp->status());
        }
        $data = $resp->json();
        return $data['records'] ?? [];
    }

    public function acknowledge(string $providerReference): array
    {
        $resp = $this->client()->post(
            $this->baseUrl . '/internal/scraper-searches/' . rawurlencode($providerReference) . '/acknowledgements',
            []
        );
        if ($resp->failed()) {
            throw new RuntimeException('OurScraperProvider acknowledge failed: ' . $resp->status());
        }
        return $resp->json();
    }
}
