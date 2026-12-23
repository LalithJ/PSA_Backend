<?php

namespace Tests\Feature;

use App\Services\SearchJobs\PythonProviderServiceClient;
use App\Services\SearchJobs\ProviderJobNotFoundException;
use App\Services\SearchJobs\ProviderResultsNotReadyException;
use App\Services\SearchJobs\SearchProviderContract;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Integration tests for PythonProviderServiceClient (step 7a) — Laravel's SINGLE
 * provider client to the standalone Python provider service (psa_api_layer).
 *
 * Uses Http::fake() so no live network / DB / vendor call is made. Verifies:
 *   - the exact method/path/headers/payload mapping (criteria ONLY, no api_order),
 *   - the STATUS TRANSLATION into the contract's `state` vocabulary,
 *   - results (incl. 409 not_ready -> retryable exception),
 *   - failure (non-2xx -> RuntimeException),
 *   - acknowledgement,
 *   - contract conformance.
 *
 * Wire contract: psa_api_layer/docs/http_api_contract.md
 * Spec: docs/provider-service-integration.md
 */
class PythonProviderServiceClientTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // The client only sends Authorization when a token is configured
        // (there is no built-in default token — M9).
        Config::set('searchjobs.provider_service_token', 'test-token');
    }

    protected function base(): string
    {
        return (string) config('searchjobs.provider_service_base_url');
    }

    public function test_implements_the_provider_contract(): void
    {
        $this->assertInstanceOf(SearchProviderContract::class, new PythonProviderServiceClient());
    }

    public function test_start_sends_criteria_only_and_returns_job_uuid(): void
    {
        Http::fake([
            $this->base() . '/internal/jobs' => Http::response(['job_uuid' => 'abc-123'], 202),
        ]);

        $p = new PythonProviderServiceClient();
        $resp = $p->start(['name' => 'Eoghan Mccabe'], 'idem-1');

        $this->assertSame('abc-123', $resp['job_uuid']);
        // The contract's `start()` yields a provider reference. The service names it
        // `job_uuid`; the client MUST also expose it as `providerReference` so
        // SearchJobService::createAttempt (provider-agnostic) stores it.
        $this->assertSame('abc-123', $resp['providerReference'] ?? null);

        Http::assertSent(function (Request $req) {
            $data = $req->data();
            return $req->url() === $this->base() . '/internal/jobs'
                && $req->method() === 'POST'
                && $data['criteria']['name'] === 'Eoghan Mccabe'
                // the SERVICE owns order: Laravel must NOT send api_order or user_roll
                && ! array_key_exists('api_order', $data)
                && ! array_key_exists('user_roll', $data)
                && ! array_key_exists('idempotencyKey', $data)
                && str_starts_with($req->header('Authorization')[0] ?? '', 'Bearer ');
        });
    }

    /**
     * @dataProvider statusMapProvider
     */
    public function test_status_translates_service_status_to_contract_state(string $service, string $expected): void
    {
        Http::fake([
            $this->base() . '/internal/jobs/ref-x' => Http::response([
                'job_uuid' => 'ref-x', 'status' => $service, 'error' => null,
                'progress' => ['phase' => 'queued', 'records' => 0],
            ]),
        ]);

        $st = (new PythonProviderServiceClient())->status('ref-x');

        $this->assertSame($expected, $st['state'], "service '$service' must map to '$expected'");
    }

    public function test_status_reads_numeric_percent_for_progress(): void
    {
        // REGRESSION (2026-10-15): the service returns a numeric top-level `percent`
        // (derived from the job status). The client must surface it as `progress` so
        // the runner stores a moving value and the React bar advances. Before the fix,
        // only the `progress` OBJECT existed -> progress fell back to 0.
        Http::fake([
            $this->base() . '/internal/jobs/ref-p' => Http::response([
                'job_uuid' => 'ref-p', 'status' => 'awaiting', 'error' => null,
                'progress' => ['phase' => 'queued', 'records' => 0],
                'percent' => 60,
            ]),
        ]);

        $st = (new PythonProviderServiceClient())->status('ref-p');

        $this->assertSame(60, $st['progress'], 'numeric percent must be surfaced as progress');
    }

    public function test_status_progress_falls_back_to_zero_without_percent(): void
    {
        Http::fake([
            $this->base() . '/internal/jobs/ref-q' => Http::response([
                'job_uuid' => 'ref-q', 'status' => 'processing', 'error' => null,
                'progress' => ['phase' => 'queued', 'records' => 0],
            ]),
        ]);

        $st = (new PythonProviderServiceClient())->status('ref-q');

        $this->assertSame(0, $st['progress']);
    }

    public static function statusMapProvider(): array
    {
        return [
            'pending'    => ['pending', 'processing'],
            'processing' => ['processing', 'processing'],
            'awaiting'   => ['awaiting', 'processing'],
            'completed'  => ['completed', 'completed'],
            'no_results' => ['no_results', 'completed'], // empty-result path reuses runner logic
            'failed'     => ['failed', 'failed'],
            'timed_out'  => ['timed_out', 'failed'],
        ];
    }

    public function test_results_returns_records_array(): void
    {
        Http::fake([
            $this->base() . '/internal/jobs/ref-y/results' => Http::response([
                'job_uuid' => 'ref-y', 'status' => 'completed',
                'records' => [
                    ['recordId' => 1, 'identityKey' => 'linkedin.com/in/a', 'promoted_data' => ['people' => ['id' => 'p1']]],
                    ['recordId' => 2, 'identityKey' => 'linkedin.com/in/b', 'promoted_data' => ['people' => ['id' => 'p2']]],
                ],
            ]),
        ]);

        $records = (new PythonProviderServiceClient())->results('ref-y');

        $this->assertCount(2, $records);
        $this->assertSame('p1', $records[0]['promoted_data']['people']['id']);
    }

    public function test_results_no_results_is_empty(): void
    {
        Http::fake([
            $this->base() . '/internal/jobs/ref-n/results' => Http::response([
                'job_uuid' => 'ref-n', 'status' => 'no_results', 'records' => [],
            ]),
        ]);

        $this->assertSame([], (new PythonProviderServiceClient())->results('ref-n'));
    }

    public function test_results_409_not_ready_raises_the_retryable_exception(): void
    {
        Http::fake([
            $this->base() . '/internal/jobs/ref-r/results' => Http::response([
                'error' => 'not_ready', 'status' => 'processing',
            ], 409),
        ]);

        $this->expectException(ProviderResultsNotReadyException::class);
        (new PythonProviderServiceClient())->results('ref-r');
    }

    public function test_results_404_raises_typed_not_found_exception(): void
    {
        // A 404 on /results (job vanished between status and results) is TERMINAL,
        // mirroring status(): the client must raise ProviderJobNotFoundException so
        // the runner terminally fails the job instead of leaving it running forever.
        Http::fake([
            $this->base() . '/internal/jobs/gone/results' => Http::response([
                'error' => 'not_found',
            ], 404),
        ]);

        $this->expectException(ProviderJobNotFoundException::class);
        (new PythonProviderServiceClient())->results('gone');
    }

    public function test_start_failure_throws(): void
    {
        Http::fake([
            $this->base() . '/internal/jobs' => Http::response(['error' => 'api_order required'], 400),
        ]);

        $this->expectException(\RuntimeException::class);
        (new PythonProviderServiceClient())->start(['name' => 'x'], 'idem-1');
    }

    public function test_status_failure_throws(): void
    {
        Http::fake([
            $this->base() . '/internal/jobs/ref-500' => Http::response(['error' => 'boom'], 500),
        ]);

        $this->expectException(\RuntimeException::class);
        (new PythonProviderServiceClient())->status('ref-500');
    }

    public function test_status_404_throws_typed_not_found_exception(): void
    {
        Http::fake([
            $this->base() . '/internal/jobs/ref-missing' => Http::response([
                'error' => 'not_found',
            ], 404),
        ]);

        $this->expectException(ProviderJobNotFoundException::class);
        (new PythonProviderServiceClient())->status('ref-missing');
    }

    public function test_acknowledge_posts_to_ack_endpoint(): void
    {
        Http::fake([
            $this->base() . '/internal/jobs/ref-z/ack' => Http::response(['acknowledged' => true]),
        ]);

        $ack = (new PythonProviderServiceClient())->acknowledge('ref-z');

        $this->assertTrue($ack['acknowledged']);
        Http::assertSent(function (Request $req) {
            return $req->url() === $this->base() . '/internal/jobs/ref-z/ack'
                && $req->method() === 'POST';
        });
    }
}
