<?php

namespace Tests\Feature;

use App\Models\ExportRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Facades\Excel;
use Tests\TestCase;

class ExportFeatureTest extends TestCase
{
    use RefreshDatabase {
        refreshDatabase as protected baseRefresh;
    }

    protected function refreshDatabase(): void
    {
        // no-op: schema created in setUp()
    }

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['export_requests', 'personal_access_tokens', 'users'] as $t) {
            Schema::dropIfExists($t);
        }

        Schema::create('users', function ($t) {
            $t->id();
            $t->string('first_name')->nullable();
            $t->string('last_name')->nullable();
            $t->string('name')->nullable();
            $t->string('email')->unique();
            $t->string('password');
            $t->foreignId('subscription_plan_id')->nullable();
            $t->integer('reveal_monthly_credits')->default(0);
            $t->integer('reveal_topup_credits')->default(0);
            $t->integer('ai_gen_monthly_credits')->default(0);
            $t->integer('ai_gen_topup_credits')->default(0);
            $t->timestamp('subscription_expires_at')->nullable();
            $t->timestamps();
        });

        Schema::create('personal_access_tokens', function ($t) {
            $t->id();
            $t->morphs('tokenable');
            $t->string('name');
            $t->string('token', 64)->unique();
            $t->text('abilities')->nullable();
            $t->timestamp('last_used_at')->nullable();
            $t->timestamp('expires_at')->nullable();
            $t->timestamps();
        });

        Schema::create('export_requests', function ($t) {
            $t->char('id', 36)->primary();
            $t->unsignedBigInteger('user_id');
            $t->char('search_id', 36)->nullable();
            $t->enum('format', ['csv', 'pdf', 'excel']);
            $t->enum('status', ['pending', 'processing', 'completed', 'failed'])->default('pending');
            $t->string('download_url')->nullable();
            $t->string('file_path')->nullable();
            $t->timestamp('completed_at')->nullable();
            $t->timestamps();
        });

        Storage::fake('local');
        Storage::fake('public');
    }

    private function makeUser(): User
    {
        return User::create([
            'first_name' => 'Export',
            'last_name' => 'Owner',
            'email' => fake()->unique()->safeEmail(),
            'password' => bcrypt('secret'),
        ]);
    }

    private function exportPayload(): array
    {
        return [
            'format' => 'csv',
            'options' => ['includeContactInfo' => true],
            'data' => [
                ['person' => [
                    'firstName' => 'John',
                    'lastName' => 'Smith',
                    'email' => 'john@acme.com',
                    'phone' => '+1 555 0100',
                ]],
            ],
        ];
    }

    /**
     * Create an export row + private file directly (for tests that do not
     * exercise the store endpoint).
     */
    private function makeExport(User $user, ?\DateTimeInterface $createdAt = null): ExportRequest
    {
        $id = (string) Str::uuid();
        $path = "exports/export_{$id}.csv";

        Storage::disk('local')->put($path, "Full Name,Email\nJohn Smith,john@acme.com\n");

        $export = ExportRequest::create([
            'id' => $id,
            'user_id' => $user->id,
            'format' => 'csv',
            'status' => 'completed',
            'file_path' => $path,
            'download_url' => "/api/exports/{$id}/download",
            'completed_at' => now(),
        ]);

        if ($createdAt !== null) {
            ExportRequest::where('id', $export->id)->update(['created_at' => $createdAt]);
            $export->refresh();
        }

        return $export;
    }

    /**
     * Expiry gate: an expired subscription blocks export creation and download.
     */
    public function test_expired_subscription_blocks_export_store_and_download(): void
    {
        $owner = $this->makeUser();
        $export = $this->makeExport($owner);
        $owner->update(['subscription_expires_at' => now()->subDays(5)]);

        $this->actingAs($owner, 'sanctum')
            ->postJson('/api/exports', $this->exportPayload())
            ->assertStatus(403)
            ->assertJsonPath('code', 'subscription_expired');

        $this->actingAs($owner, 'sanctum')
            ->getJson("/api/exports/{$export->id}/download")
            ->assertStatus(403)
            ->assertJsonPath('code', 'subscription_expired');

        $this->assertDatabaseCount('export_requests', 1);
    }

    public function test_export_is_stored_privately_with_uuid_name_and_ownership_row(): void
    {
        $user = $this->makeUser();

        $response = $this->actingAs($user, 'sanctum')
            ->postJson('/api/exports', $this->exportPayload())
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('count', 1);

        $id = $response->json('id');
        $export = ExportRequest::findOrFail($id);

        $this->assertSame($user->id, $export->user_id);
        $this->assertSame('completed', $export->status);
        $this->assertMatchesRegularExpression('/^exports\/export_[0-9a-f-]{36}\.csv$/', $export->file_path);

        // File is on the private disk and NOT on the public disk.
        Storage::disk('local')->assertExists($export->file_path);
        Storage::disk('public')->assertMissing($export->file_path);

        $this->assertStringContainsString("/api/exports/{$id}/download", $response->json('downloadUrl'));
    }

    public function test_export_download_requires_authentication(): void
    {
        $owner = $this->makeUser();
        $export = $this->makeExport($owner);

        $this->flushHeaders();
        $this->getJson("/api/exports/{$export->id}/download")->assertStatus(401);
    }

    public function test_export_download_is_owner_scoped(): void
    {
        $owner = $this->makeUser();
        $other = $this->makeUser();
        $export = $this->makeExport($owner);

        $this->actingAs($other, 'sanctum')
            ->getJson("/api/exports/{$export->id}/download")
            ->assertStatus(404);
    }

    public function test_owner_can_download_export(): void
    {
        $owner = $this->makeUser();
        $export = $this->makeExport($owner);

        $response = $this->actingAs($owner, 'sanctum')
            ->get("/api/exports/{$export->id}/download");

        $response->assertOk();
        $this->assertStringContainsString('john@acme.com', $response->streamedContent());
    }

    /**
     * C3 contract: the SPA downloads the file with a bearer token, reads the
     * filename from Content-Disposition and saves the body as a Blob. The
     * header must therefore be present and carry the file extension.
     */
    public function test_owner_download_exposes_content_disposition_filename(): void
    {
        $owner = $this->makeUser();
        $export = $this->makeExport($owner);

        $response = $this->actingAs($owner, 'sanctum')
            ->get("/api/exports/{$export->id}/download");

        $response->assertOk();
        $disposition = (string) $response->headers->get('content-disposition');
        $this->assertStringContainsString('attachment', $disposition);
        $this->assertStringContainsString('export.csv', $disposition);
    }

    public function test_expired_export_download_returns_410(): void
    {
        $owner = $this->makeUser();
        $export = $this->makeExport($owner, now()->subDays(8));

        $this->actingAs($owner, 'sanctum')
            ->getJson("/api/exports/{$export->id}/download")
            ->assertStatus(410);
    }

    public function test_prune_command_removes_expired_exports_only(): void
    {
        $owner = $this->makeUser();
        $old = $this->makeExport($owner, now()->subDays(8));
        $fresh = $this->makeExport($owner);

        $this->artisan('exports:prune')->assertSuccessful();

        $this->assertDatabaseMissing('export_requests', ['id' => $old->id]);
        $this->assertDatabaseHas('export_requests', ['id' => $fresh->id]);
        Storage::disk('local')->assertMissing($old->file_path);
        Storage::disk('local')->assertExists($fresh->file_path);
    }

    public function test_index_lists_only_own_exports(): void
    {
        $owner = $this->makeUser();
        $other = $this->makeUser();
        $mine = $this->makeExport($owner);
        $this->makeExport($other);

        $this->actingAs($owner, 'sanctum')
            ->getJson('/api/exports')
            ->assertOk()
            ->assertJsonCount(1, 'exports')
            ->assertJsonPath('exports.0.id', $mine->id)
            ->assertJsonPath('exports.0.downloadUrl', $mine->download_url);
    }

    /**
     * F7: the exports list must be bounded like the other N13 lists.
     */
    public function test_index_is_capped_at_500_rows(): void
    {
        $owner = $this->makeUser();
        $now = now();

        $rows = [];
        for ($i = 0; $i < 501; $i++) {
            $rows[] = [
                'id' => (string) Str::uuid(),
                'user_id' => $owner->id,
                'format' => 'csv',
                'status' => 'completed',
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        foreach (array_chunk($rows, 200) as $chunk) {
            DB::table('export_requests')->insert($chunk);
        }

        $this->actingAs($owner, 'sanctum')
            ->getJson('/api/exports')
            ->assertOk()
            ->assertJsonCount(500, 'exports');
    }

    public function test_export_requires_data_and_valid_format(): void
    {
        $user = $this->makeUser();

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/exports', ['format' => 'csv', 'data' => []])
            ->assertStatus(422);

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/exports', [
                'format' => 'exe',
                'data' => [['person' => ['firstName' => 'A', 'lastName' => 'B']]],
            ])
            ->assertStatus(422);
    }

    public function test_export_neutralises_spreadsheet_formula_injection(): void
    {
        $user = $this->makeUser();

        $payload = [
            'format' => 'csv',
            'options' => ['includeBio' => true],
            'data' => [[
                'person' => [
                    'firstName' => '=HYPERLINK("http://evil.example")',
                    'lastName' => 'X',
                    'bio' => '+SUM(A1:A2)',
                ],
            ]],
        ];

        $response = $this->actingAs($user, 'sanctum')
            ->postJson('/api/exports', $payload)
            ->assertOk();

        $export = ExportRequest::findOrFail($response->json('id'));
        $content = Storage::disk('local')->get($export->file_path);

        $this->assertStringContainsString("'=HYPERLINK", $content);
        $this->assertStringContainsString("'+SUM", $content);
    }

    public function test_export_rejects_more_than_5000_rows(): void
    {
        $user = $this->makeUser();

        $rows = array_fill(0, 5001, ['person' => ['firstName' => 'A', 'lastName' => 'B']]);

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/exports', ['format' => 'csv', 'data' => $rows])
            ->assertStatus(422)
            ->assertJsonValidationErrors('data');

        $this->assertDatabaseCount('export_requests', 0);
    }

    public function test_export_failure_returns_generic_message_and_removes_the_file(): void
    {
        $user = $this->makeUser();

        // Force the writer to fail with an internal path in the message.
        Excel::shouldReceive('store')->once()->andThrow(new \RuntimeException('disk full: /var/secret/path'));

        $response = $this->actingAs($user, 'sanctum')
            ->postJson('/api/exports', $this->exportPayload());

        $response->assertStatus(500)
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'Export failed.');

        // No internal detail may leak to the client.
        $this->assertStringNotContainsString('disk full', $response->getContent());
        $this->assertStringNotContainsString('/var/secret/path', $response->getContent());

        // Nothing half-written is left on the private disk and no row is created.
        $this->assertSame([], Storage::disk('local')->allFiles('exports'));
        $this->assertDatabaseCount('export_requests', 0);
    }

    /**
     * N7: malformed entries are rejected instead of throwing a 500.
     */
    public function test_export_rejects_malformed_data_entries(): void
    {
        $user = $this->makeUser();

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/exports', ['format' => 'csv', 'data' => ['x']])
            ->assertStatus(422)
            ->assertJsonValidationErrors('data.0');

        $this->assertDatabaseCount('export_requests', 0);
    }

    /**
     * N7: nested arrays inside a row must be flattened, not crash implode() or
     * htmlspecialchars() during CSV / PDF generation.
     */
    public function test_export_flattens_nested_values_instead_of_500(): void
    {
        $user = $this->makeUser();

        $payload = [
            'format' => 'csv',
            'options' => [
                'includeSkills' => true,
                'includeEducation' => true,
                'includeBio' => true,
            ],
            'data' => [[
                'person' => [
                    'firstName' => 'Nested',
                    'lastName' => 'Values',
                    'skills' => [['nested'], 'PHP'],
                    'education' => ['bad', ['degree' => 'BSc', 'institution' => 'Uni']],
                    'bio' => ['x' => 1],
                ],
            ]],
        ];

        $response = $this->actingAs($user, 'sanctum')
            ->postJson('/api/exports', $payload)
            ->assertOk();

        $export = ExportRequest::findOrFail($response->json('id'));
        $content = Storage::disk('local')->get($export->file_path);
        $this->assertStringContainsString('Nested Values', $content);
        $this->assertStringContainsString('PHP', $content);

        // PDF path renders through Blade (htmlspecialchars) - must not 500 either.
        $this->actingAs($user, 'sanctum')
            ->postJson('/api/exports', array_merge($payload, ['format' => 'pdf']))
            ->assertOk();
    }

    public function test_retired_connection_routes_are_not_registered(): void
    {
        $user = $this->makeUser();

        $this->actingAs($user, 'sanctum')->getJson('/api/connections')->assertStatus(404);
        $this->actingAs($user, 'sanctum')->getJson('/api/people/suggestions/connections')->assertStatus(404);
    }
}
