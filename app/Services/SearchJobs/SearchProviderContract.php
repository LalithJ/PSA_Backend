<?php

namespace App\Services\SearchJobs;

use App\Models\SearchProviderAttempt;

/**
 * Unified provider contract (Search-Jobs). Every data-finding provider that the
 * top-level search layer can call implements this — the internal own_api,
 * anysite, apollo, or future ones — so orchestration above is provider-agnostic.
 *
 * The layered model (per-attempt) is already in place for fallback/chaining, but
 * L4 wires a SINGLE provider (OwnApi) per job. Kept minimal here.
 */
interface SearchProviderContract
{
    /** Start a search, recording/returning a provider reference (job uuid on the provider side). */
    public function start(array $criteria, string $idempotencyKey): array;

    /** Fetch native status/progress. Returns ['state','progress','error',...]. */
    public function status(string $providerReference): array;

    /** Fetch a completed job's promoted_data records. Returns array of ['sourceRecordId','promoted_data']. */
    public function results(string $providerReference): array;

    /** Ack an ingested job (job-scoped). Marks the whole job downloaded. */
    public function acknowledge(string $providerReference): array;
}
