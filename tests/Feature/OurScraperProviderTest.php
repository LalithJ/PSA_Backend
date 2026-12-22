<?php

namespace Tests\Feature;

use App\Services\SearchJobs\OurScraperProvider;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Unit tests for OurScraperProvider (the Laravel->scraper-API HTTP client), L4.
 * Uses Http::fake() so no live network / DB is required. Verifies the exact
 * method/path/headers/payload mapping and response parsing against the scraper
 * API's job-scoped JSON contract.
 */
class OurScraperProviderTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // The client only sends Authorization when a token is configured
        // (there is no built-in default token — M9).
        Config::set('searchjobs.token', 'test-token');
    }

    public function test_start_posts_criteria_and_returns_reference(): void
    {
        Http::fake([
            'http://127.0.0.1:9800/internal/scraper-searches' => Http::response([
                'providerReference' => 'abc-123',
                'state' => 'queued',
            ], 202),
        ]);

        $p = new OurScraperProvider();
        $resp = $p->start(['name' => 'Wasim', 'location' => 'us'], 'idem-1');

        $this->assertSame('abc-123', $resp['providerReference']);
        $this->assertSame('queued', $resp['state']);

        Http::assertSent(function (Request $req) {
            return $req->url() === 'http://127.0.0.1:9800/internal/scraper-searches'
                && $req->method() === 'POST'
                && $req->data()['idempotencyKey'] === 'idem-1'
                && $req->data()['criteria']['name'] === 'Wasim'
                && str_starts_with($req->header('Authorization')[0] ?? '', 'Bearer ');
        });
    }

    public function test_status_gets_and_parses_native_state(): void
    {
        Http::fake([
            'http://127.0.0.1:9800/internal/scraper-searches/ref-x' => Http::response([
                'reference' => 'ref-x',
                'state' => 'completed',
                'progress' => 100,
                'downloadStatus' => 'not_downloaded',
            ]),
        ]);

        $p = new OurScraperProvider();
        $st = $p->status('ref-x');

        $this->assertSame('completed', $st['state']);
        $this->assertSame(100, $st['progress']);
        $this->assertSame('not_downloaded', $st['downloadStatus']);
    }

    public function test_results_returns_records_array(): void
    {
        Http::fake([
            'http://127.0.0.1:9800/internal/scraper-searches/ref-y/results' => Http::response([
                'jobUuid' => 'ref-y',
                'status' => 'completed',
                'records' => [
                    ['sourceRecordId' => 'u1', 'promoted_data' => ['people' => ['id' => 'p1']]],
                    ['sourceRecordId' => 'u2', 'promoted_data' => ['people' => ['id' => 'p2']]],
                ],
            ]),
        ]);

        $p = new OurScraperProvider();
        $records = $p->results('ref-y');

        $this->assertCount(2, $records);
        $this->assertSame('p1', $records[0]['promoted_data']['people']['id']);
    }

    public function test_acknowledge_posts_to_ack_endpoint(): void
    {
        Http::fake([
            'http://127.0.0.1:9800/internal/scraper-searches/ref-z/acknowledgements' => Http::response([
                'reference' => 'ref-z', 'acknowledged' => true, 'downloadStatus' => 'downloaded',
            ]),
        ]);

        $p = new OurScraperProvider();
        $ack = $p->acknowledge('ref-z');

        $this->assertTrue($ack['acknowledged']);
        $this->assertSame('downloaded', $ack['downloadStatus']);
        Http::assertSent(function (Request $req) {
            return $req->url() === 'http://127.0.0.1:9800/internal/scraper-searches/ref-z/acknowledgements'
                && $req->method() === 'POST';
        });
    }

    // ---- P1: parity with PythonProviderServiceClient -------------------------

    public function test_status_404_throws_provider_job_not_found(): void
    {
        Http::fake([
            'http://127.0.0.1:9800/internal/scraper-searches/ref-404' => Http::response(['error' => 'not_found'], 404),
        ]);

        $this->expectException(\App\Services\SearchJobs\ProviderJobNotFoundException::class);

        (new OurScraperProvider())->status('ref-404');
    }

    public function test_results_404_throws_provider_job_not_found(): void
    {
        Http::fake([
            'http://127.0.0.1:9800/internal/scraper-searches/ref-404/results' => Http::response(['error' => 'not_found'], 404),
        ]);

        $this->expectException(\App\Services\SearchJobs\ProviderJobNotFoundException::class);

        (new OurScraperProvider())->results('ref-404');
    }

    public function test_results_409_returns_empty_array(): void
    {
        Http::fake([
            'http://127.0.0.1:9800/internal/scraper-searches/ref-409/results' => Http::response(['error' => 'not_ready'], 409),
        ]);

        $this->assertSame([], (new OurScraperProvider())->results('ref-409'));
    }
}
