<?php

namespace Tests\Feature;

use App\Enums\FederationJobRunStatus;
use App\Events\FederationProcessed;
use App\Events\FederationProcessingFailed;
use App\Jobs\ArchiveFederatedDatasetsChunk;
use App\Jobs\CreateFederatedDatasetJob;
use App\Jobs\ProcessFederation;
use App\Jobs\SendEmailCustomIntegration;
use App\Jobs\UpdateFederatedDatasetJob;
use App\Models\Dataset;
use App\Models\DatasetVersion;
use App\Models\Federation;
use App\Models\FederationJobRun;
use App\Models\Team;
use App\Models\TeamHasFederation;
use App\Services\FederationService;
use App\Services\GatewayMetadataIngestionService;
use App\Services\GoogleSecretManagerService;
use App\Services\DatasetService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;
use Tests\Traits\MockExternalApis;

class ProcessFederationJobTest extends TestCase
{
    use MockExternalApis {
        setUp as commonSetUp;
    }

    private const BASE_URL = 'https://test-federation.example.com';
    private const DATASETS_PATH = '/api/v1/datasets';
    private const DATASET_PATH = '/api/v1/datasets/{id}';

    public function setUp(): void
    {
        $this->commonSetUp();
    }

    private function mockGsms(): void
    {
        $this->mock(GoogleSecretManagerService::class);
    }

    private function makeFederation(): array
    {
        $team = Team::factory()->create();
        $federation = Federation::factory()->create([
            'auth_type' => 'NO_AUTH',
            'endpoint_baseurl' => self::BASE_URL,
            'endpoint_datasets' => self::DATASETS_PATH,
            'endpoint_dataset' => self::DATASET_PATH,
            'enabled' => true,
            'tested' => true,
            'is_running' => false,
        ]);
        TeamHasFederation::create([
            'team_id' => $team->id,
            'federation_id' => $federation->id,
        ]);
        return [$team, $federation];
    }

    private function makeAuthenticatedFederation(string $authType, string $secretLocation = 'projects/test/secrets/federation-token'): array
    {
        $team = Team::factory()->create();
        $federation = Federation::factory()->create([
            'auth_type' => $authType,
            'auth_secret_key_location' => $secretLocation,
            'endpoint_baseurl' => self::BASE_URL,
            'endpoint_datasets' => self::DATASETS_PATH,
            'endpoint_dataset' => self::DATASET_PATH,
            'enabled' => true,
            'tested' => true,
            'is_running' => false,
        ]);
        TeamHasFederation::create([
            'team_id' => $team->id,
            'federation_id' => $federation->id,
        ]);
        return [$team, $federation];
    }

    private function catalogueUrlPattern(): string
    {
        return self::BASE_URL . self::DATASETS_PATH . '*';
    }

    private function datasetUrlPattern(string $pid): string
    {
        return self::BASE_URL . str_replace('{id}', $pid, self::DATASET_PATH) . '*';
    }

    private function fakeRemoteCatalogue(array $items): void
    {
        Http::fake([
            $this->catalogueUrlPattern() => Http::response(['items' => $items], 200),
        ]);
    }

    /**
     * Simulates a real remote server that enforces auth (BEARER or API_KEY)
     * on every request — both the initial catalogue-list connection and any
     * subsequent per-dataset lookups. Requests without the exact expected
     * credential are rejected with 401, exactly like a real auth-gated
     * endpoint would.
     */
    private function fakeAuthenticatingRemoteServer(
        string $authType,
        string $expectedCredential,
        array $catalogueItems,
        array $datasetBodiesByPid = [],
    ): void {
        Http::fake(function ($request) use ($authType, $expectedCredential, $catalogueItems, $datasetBodiesByPid) {
            // Only intercept calls to the simulated federation host — let any
            // other request (e.g. the real internal TRASER/MMC translation
            // call) fall through to whatever stub already handles it.
            if (parse_url($request->url(), PHP_URL_HOST) !== parse_url(self::BASE_URL, PHP_URL_HOST)) {
                return null;
            }

            $receivedCredential = match ($authType) {
                'BEARER' => $request->header('Authorization')[0] ?? null,
                'API_KEY' => $request->header('apikey')[0] ?? null,
            };
            $expectedHeaderValue = $authType === 'BEARER' ? "Bearer {$expectedCredential}" : $expectedCredential;

            if ($receivedCredential !== $expectedHeaderValue) {
                return Http::response(['error' => 'unauthorized'], 401);
            }

            $path = parse_url($request->url(), PHP_URL_PATH);

            if ($path === self::DATASETS_PATH) {
                return Http::response(['items' => $catalogueItems], 200);
            }

            foreach ($datasetBodiesByPid as $pid => $body) {
                if (str_ends_with($path, "/{$pid}")) {
                    return Http::response($body, 200);
                }
            }

            return Http::response(['error' => 'not found'], 404);
        });
    }

    private function makeGmiDataset(int $teamId, string $pid, string $status = Dataset::STATUS_ACTIVE): Dataset
    {
        return Dataset::create([
            'user_id' => $this->currentUser['id'],
            'pid' => $pid,
            'team_id' => $teamId,
            'create_origin' => Dataset::ORIGIN_GMI,
            'status' => $status,
        ]);
    }

    public function test_job_dispatched_to_federation_queue(): void
    {
        Queue::fake();
        [, $federation] = $this->makeFederation();

        ProcessFederation::dispatch($federation);

        Queue::assertPushedOn('federation', ProcessFederation::class);
    }

    public function test_job_timeout_is_120_seconds(): void
    {
        [, $federation] = $this->makeFederation();

        $job = new ProcessFederation($federation);

        $this->assertSame(120, $job->timeout);
    }

    public function test_job_has_three_retries(): void
    {
        [, $federation] = $this->makeFederation();

        $job = new ProcessFederation($federation);

        $this->assertSame(3, $job->tries);
    }

    public function test_is_running_cleared_after_successful_handle(): void
    {
        [, $federation] = $this->makeFederation();
        $this->mockGsms();
        $this->fakeRemoteCatalogue([]);

        (new ProcessFederation($federation))->handle();

        $this->assertFalse($federation->fresh()->is_running);
    }

    public function test_error_cleared_when_remote_returns_empty_items_after_prior_failure(): void
    {
        [, $federation] = $this->makeFederation();
        $federation->update([
            'error' => true,
            'error_text' => 'a previous connection failure',
        ]);
        $this->mockGsms();
        $this->fakeRemoteCatalogue([]);

        (new ProcessFederation($federation))->handle();

        $fresh = $federation->fresh();
        $this->assertFalse($fresh->error);
        $this->assertNull($fresh->error_text);
    }

    public function test_run_with_per_item_history_failures_records_error_and_skips_success_event(): void
    {
        [$team, $federation] = $this->makeFederation();
        $this->mockGsms();
        $this->fakeRemoteCatalogue([]);

        Event::fake([FederationProcessed::class]);

        $job = new ProcessFederation($federation);
        FederationJobRun::recordDatasetOutcome($team->id, $federation->id, 'bad-pid', $job->jobUuid, 'some translation error', FederationJobRunStatus::FAILED, 1);

        $job->handle();

        Event::assertNotDispatched(FederationProcessed::class);

        $fresh = $federation->fresh();
        $this->assertFalse($fresh->is_running);
        $this->assertTrue($fresh->error);
        $this->assertStringContainsString($job->jobUuid, $fresh->error_text);
    }

    public function test_is_running_stays_true_after_a_hard_failure_pending_retry(): void
    {
        // A retry is Laravel re-running handle() against the SAME job
        // dispatch (same jobUuid, attempts() incrementing) — is_running
        // must stay claimed across that gap. Clearing it after every failed
        // attempt (the old behavior) opened a window where a second,
        // unrelated dispatch for this federation could start concurrently
        // while a retry was still pending. It's only released once retries
        // are truly exhausted, via failed() -> FederationProcessingFailed
        // (covered by ProcessFederationFailureTest).
        [, $federation] = $this->makeFederation();
        $this->mockGsms();

        Http::fake([
            $this->catalogueUrlPattern() => Http::response([], 503),
        ]);

        try {
            (new ProcessFederation($federation))->handle();
        } catch (\RuntimeException) {
            // expected — we're verifying is_running below, not the exception itself
        }

        $this->assertTrue($federation->fresh()->is_running);
    }

    public function test_first_attempt_is_a_no_op_when_federation_is_already_running(): void
    {
        // The concurrency guard: a genuinely separate dispatch for a
        // federation that's mid-run (e.g. a manual runNow() overlapping a
        // scheduled run) must not touch anything — no catalogue call, no
        // history rows, is_running left exactly as the other run set it.
        [, $federation] = $this->makeFederation();
        $federation->update(['is_running' => true]);
        $this->mockGsms();

        Http::fake([
            $this->catalogueUrlPattern() => Http::response(['items' => []], 200),
        ]);

        (new ProcessFederation($federation))->handle();

        Http::assertNothingSent();
        $this->assertTrue($federation->fresh()->is_running);
        $this->assertDatabaseCount('federation_job_runs', 0);
    }

    public function test_second_attempt_does_not_reject_itself_as_already_running(): void
    {
        [, $federation] = $this->makeFederation();
        $federation->update(['is_running' => true]);
        $this->mockGsms();
        $this->fakeRemoteCatalogue([]);

        $job = $this->getMockBuilder(ProcessFederation::class)
            ->setConstructorArgs([$federation])
            ->onlyMethods(['attempts'])
            ->getMock();
        $job->method('attempts')->willReturn(2);

        $job->handle();

        $this->assertFalse($federation->fresh()->is_running);
    }

    public function test_non_200_remote_catalogue_throws_runtime_exception(): void
    {
        [, $federation] = $this->makeFederation();
        $this->mockGsms();

        Http::fake([
            $this->catalogueUrlPattern() => Http::response(['error' => 'unavailable'], 503),
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/non-200 status 503/');

        (new ProcessFederation($federation))->handle();
    }

    public function test_runtime_exception_message_includes_url_and_body(): void
    {
        [, $federation] = $this->makeFederation();
        $this->mockGsms();

        Http::fake([
            $this->catalogueUrlPattern() => Http::response('Gateway Timeout', 504),
        ]);

        try {
            (new ProcessFederation($federation))->handle();
            $this->fail('Expected RuntimeException was not thrown');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('504', $e->getMessage());
            $this->assertStringContainsString(self::BASE_URL, $e->getMessage());
        }
    }

    public function test_local_gmi_dataset_absent_from_remote_is_archived(): void
    {
        [$team, $federation] = $this->makeFederation();
        $this->mockGsms();

        // "shared" exists in both remote and local — prevents early abort, no create/archive for it
        $this->makeGmiDataset($team->id, 'shared-pid');
        $toArchive = $this->makeGmiDataset($team->id, 'to-archive-pid');

        Http::fake([
            $this->catalogueUrlPattern() => Http::response([
                'items' => [['persistentId' => 'shared-pid', 'version' => '1.0']],
            ], 200),
            $this->datasetUrlPattern('shared-pid') => Http::response([], 404), // skip update
        ]);

        (new ProcessFederation($federation))->handle();

        $this->assertSame(Dataset::STATUS_ARCHIVED, $toArchive->fresh()->status);
    }

    public function test_non_gmi_dataset_absent_from_remote_is_not_archived(): void
    {
        [$team, $federation] = $this->makeFederation();
        $this->mockGsms();

        $this->makeGmiDataset($team->id, 'shared-pid');

        $manualDataset = Dataset::create([
            'user_id' => $this->currentUser['id'],
            'pid' => 'manual-pid',
            'team_id' => $team->id,
            'create_origin' => Dataset::ORIGIN_MANUAL,
            'status' => Dataset::STATUS_ACTIVE,
        ]);

        Http::fake([
            $this->catalogueUrlPattern() => Http::response([
                'items' => [['persistentId' => 'shared-pid', 'version' => '1.0']],
            ], 200),
            $this->datasetUrlPattern('shared-pid') => Http::response([], 404),
        ]);

        (new ProcessFederation($federation))->handle();

        $this->assertSame(Dataset::STATUS_ACTIVE, $manualDataset->fresh()->status);
    }

    private function makeVersion(Dataset $dataset, int $teamId, string $version = '1.0'): DatasetVersion
    {
        return DatasetVersion::create([
            'dataset_id' => $dataset->id,
            'metadata' => ['metadata' => ['required' => ['version' => $version]]],
            'version' => 1,
            'provider_team_id' => $teamId,
            'application_type' => 'dataset',
        ]);
    }

    public function test_archived_gmi_dataset_reappearing_in_remote_is_republished(): void
    {
        [$team, $federation] = $this->makeFederation();
        $this->mockGsms();

        $archived = $this->makeGmiDataset($team->id, 'reappeared-pid', Dataset::STATUS_ARCHIVED);
        $this->makeVersion($archived, $team->id, '1.0');

        Http::fake([
            $this->catalogueUrlPattern() => Http::response([
                'items' => [['persistentId' => 'reappeared-pid', 'version' => '1.0']],
            ], 200),
            $this->datasetUrlPattern('reappeared-pid') => Http::response(
                ['metadata' => ['required' => ['version' => '1.0']]],
                200
            ),
        ]);

        (new ProcessFederation($federation))->handle();

        $this->assertSame(Dataset::STATUS_ACTIVE, $archived->fresh()->status);
    }

    public function test_archived_gmi_dataset_not_republished_when_active_dataset_already_shares_pid(): void
    {
        [$team, $federation] = $this->makeFederation();
        $this->mockGsms();

        // Simulates: dataset was archived after dropping out of the remote catalogue, then a
        // fresh dataset was independently (re)created under the same PID and is already live.
        $archived = $this->makeGmiDataset($team->id, 'conflict-pid', Dataset::STATUS_ARCHIVED);
        $this->makeVersion($archived, $team->id, '1.0');

        $active = $this->makeGmiDataset($team->id, 'conflict-pid', Dataset::STATUS_ACTIVE);
        $this->makeVersion($active, $team->id, '1.0');

        Http::fake([
            $this->catalogueUrlPattern() => Http::response([
                'items' => [['persistentId' => 'conflict-pid', 'version' => '1.0']],
            ], 200),
            $this->datasetUrlPattern('conflict-pid') => Http::response(
                ['metadata' => ['required' => ['version' => '1.0']]],
                200
            ),
        ]);

        (new ProcessFederation($federation))->handle();

        // Neither record should be disturbed: the archived one must not be silently
        // republished alongside an already-active dataset carrying the same PID.
        $this->assertSame(Dataset::STATUS_ARCHIVED, $archived->fresh()->status);
        $this->assertSame(Dataset::STATUS_ACTIVE, $active->fresh()->status);
    }

    public function test_update_skips_gracefully_when_dataset_version_is_missing(): void
    {
        [$team, $federation] = $this->makeFederation();
        $this->mockGsms();

        // Dataset exists locally but has NO DatasetVersion record
        $this->makeGmiDataset($team->id, 'no-version-pid');

        Http::fake([
            $this->catalogueUrlPattern() => Http::response([
                'items' => [['persistentId' => 'no-version-pid', 'version' => '2.0']],
            ], 200),
            $this->datasetUrlPattern('no-version-pid') => Http::response(['metadata' => []], 200),
        ]);

        // Should complete without throwing
        (new ProcessFederation($federation))->handle();

        $this->assertSame(
            Dataset::STATUS_ACTIVE,
            Dataset::where('pid', 'no-version-pid')->first()->status
        );
    }

    public function test_update_skips_gracefully_when_version_key_is_absent_from_metadata(): void
    {
        Queue::fake();

        [$team, $federation] = $this->makeFederation();
        $this->mockGsms();

        $dataset = $this->makeGmiDataset($team->id, 'bad-meta-pid');

        // DatasetVersion exists but has no 'required.version' path in metadata
        DatasetVersion::create([
            'dataset_id' => $dataset->id,
            'metadata' => ['metadata' => ['required' => ['title' => 'No version here']]],
            'version' => 1,
            'provider_team_id' => $team->id,
            'application_type' => 'dataset',
        ]);

        Http::fake([
            $this->catalogueUrlPattern() => Http::response([
                'items' => [['persistentId' => 'bad-meta-pid', 'version' => '2.0']],
            ], 200),
            $this->datasetUrlPattern('bad-meta-pid') => Http::response(['metadata' => []], 200),
        ]);

        (new ProcessFederation($federation))->handle();

        $this->assertSame(
            Dataset::STATUS_ACTIVE,
            Dataset::where('pid', 'bad-meta-pid')->first()->status
        );
    }

    public function test_create_exception_catch_block_logs_real_message(): void
    {
        [$team, $federation] = $this->makeFederation();

        $mockGsms = $this->createMock(GoogleSecretManagerService::class);
        $mockGmi = $this->createMock(GatewayMetadataIngestionService::class);
        $mockGmi->method('getTeam')->willReturn($team->id);
        $mockDatasets = $this->createMock(DatasetService::class);
        $mockDatasets->method('create')
            ->willThrowException(new \Exception('meaningful error from the save'));

        Http::fake([
            $this->datasetUrlPattern('new-pid') => Http::response(['metadata' => []], 200),
        ]);

        Log::spy();

        // Use a concrete class that exercises the trait method directly
        $trait = new class () {
            use \App\Traits\GatewayMetadataIngestionTrait;
        };

        $trait->createFederatedDataset(
            $federation,
            'new-pid',
            ['persistentId' => 'new-pid', 'version' => '1.0'],
            $mockGsms,
            $mockGmi,
            'job_uuid',
            1,
            $mockDatasets,
        );

        Log::shouldHaveReceived('error')
            ->once()
            ->withArgs(
                fn (string $msg) =>
                str_contains($msg, 'meaningful error from the save')
            );
    }

    public function test_create_exception_stores_safe_message_not_raw_exception(): void
    {
        [$team, $federation] = $this->makeFederation();

        $sensitiveMessage = 'projects/987760029877/secrets/prod-mfs-17: binding failed for segment {project=*}';

        $mockGsms = $this->createMock(GoogleSecretManagerService::class);
        $mockGmi  = $this->createMock(GatewayMetadataIngestionService::class);
        $mockGmi->method('getTeam')->willReturn($team->id);
        $mockDatasets = $this->createMock(DatasetService::class);
        $mockDatasets->method('create')
            ->willThrowException(new \Exception($sensitiveMessage));

        Http::fake([
            $this->datasetUrlPattern('new-pid') => Http::response(['metadata' => []], 200),
        ]);

        $trait = new class () {
            use \App\Traits\GatewayMetadataIngestionTrait;
        };

        $trait->createFederatedDataset(
            $federation,
            'new-pid',
            ['persistentId' => 'new-pid', 'version' => '1.0'],
            $mockGsms,
            $mockGmi,
            'test-job-uuid',
            1,
            $mockDatasets,
        );

        $record = \App\Models\FederationJobRun::where('pid', 'new-pid')->first();
        $this->assertNotNull($record);
        $this->assertSame(FederationJobRunStatus::FAILED, $record->status);
        $this->assertStringNotContainsString($sensitiveMessage, $record->details['message']);
        $this->assertStringContainsString('unexpected error', $record->details['message']);
        $this->assertStringContainsString('test-job-uuid', $record->details['message']);
    }

    public function test_update_exception_stores_safe_message_not_raw_exception(): void
    {
        [$team, $federation] = $this->makeFederation();

        $sensitiveMessage = 'projects/987760029877/secrets/prod-mfs-17: binding failed for segment {project=*}';

        $dataset = $this->makeGmiDataset($team->id, 'existing-pid');

        $mockGsms = $this->createMock(GoogleSecretManagerService::class);
        $mockGmi  = $this->createMock(GatewayMetadataIngestionService::class);
        $mockGmi->method('getTeam')->willReturn($team->id);

        // Override makeDatasetUrl to throw with the sensitive message — this fires inside
        // the try block, reliably triggering the catch without needing an Http fake.
        $sensitiveMessageCopy = $sensitiveMessage;
        $trait = new class ($sensitiveMessageCopy) {
            use \App\Traits\GatewayMetadataIngestionTrait;

            private string $boom;

            public function __construct(string $boom)
            {
                $this->boom = $boom;
            }

            public function makeDatasetUrl(\App\Models\Federation $federation, array $data): string
            {
                throw new \RuntimeException($this->boom);
            }
        };

        $trait->updateFederatedDataset(
            $federation,
            'existing-pid',
            ['persistentId' => 'existing-pid', 'version' => '2.0'],
            $dataset,
            $mockGsms,
            $mockGmi,
            'test-job-uuid',
            1,
            app(DatasetService::class),
        );

        $record = \App\Models\FederationJobRun::where('pid', 'existing-pid')->first();
        $this->assertNotNull($record);
        $this->assertSame(FederationJobRunStatus::FAILED, $record->status);
        $this->assertStringNotContainsString($sensitiveMessage, $record->details['message']);
        $this->assertStringContainsString('unexpected error', $record->details['message']);
        $this->assertStringContainsString('test-job-uuid', $record->details['message']);
    }

    public function test_create_dataset_request_includes_auth_header(): void
    {
        $team = Team::factory()->create();
        $federation = Federation::factory()->create([
            'auth_type' => 'BEARER',
            'auth_secret_key_location' => 'projects/test/secrets/federation-token',
            'endpoint_baseurl' => self::BASE_URL,
            'endpoint_datasets' => self::DATASETS_PATH,
            'endpoint_dataset' => self::DATASET_PATH,
            'enabled' => true,
            'tested' => true,
            'is_running' => false,
        ]);
        TeamHasFederation::create([
            'team_id' => $team->id,
            'federation_id' => $federation->id,
        ]);

        $this->mock(GoogleSecretManagerService::class, function ($mock) {
            $mock->shouldReceive('getSecret')->andReturn(json_encode(['bearer_token' => 'test-token-value']));
        });

        Http::fake([
            // Dataset-specific pattern registered before the catalogue wildcard —
            // Http::fake matches in registration order, and the catalogue pattern's
            // trailing '*' would otherwise also swallow this more specific URL.
            $this->datasetUrlPattern('new-pid') => Http::response(['metadata' => []], 404),
            $this->catalogueUrlPattern() => Http::response([
                'items' => [['persistentId' => 'new-pid', 'version' => '1.0']],
            ], 200),
        ]);

        (new ProcessFederation($federation))->handle();

        Http::assertSent(function ($request) {
            return str_contains($request->url(), '/api/v1/datasets/new-pid')
                && $request->hasHeader('Authorization', 'Bearer test-token-value');
        });
    }

    public function test_update_dataset_request_includes_auth_header(): void
    {
        [$team, $federation] = $this->makeFederation();
        $federation->update([
            'auth_type' => 'BEARER',
            'auth_secret_key_location' => 'projects/test/secrets/federation-token',
        ]);

        $dataset = $this->makeGmiDataset($team->id, 'existing-pid');
        DatasetVersion::create([
            'dataset_id' => $dataset->id,
            'metadata' => ['metadata' => ['required' => ['version' => '1.0']]],
            'version' => 1,
            'provider_team_id' => $team->id,
            'application_type' => 'dataset',
        ]);

        $this->mock(GoogleSecretManagerService::class, function ($mock) {
            $mock->shouldReceive('getSecret')->andReturn(json_encode(['bearer_token' => 'test-token-value']));
        });

        Http::fake([
            $this->datasetUrlPattern('existing-pid') => Http::response(['metadata' => []], 404),
            $this->catalogueUrlPattern() => Http::response([
                'items' => [['persistentId' => 'existing-pid', 'version' => '2.0']],
            ], 200),
        ]);

        (new ProcessFederation($federation))->handle();

        Http::assertSent(function ($request) {
            return str_contains($request->url(), '/api/v1/datasets/existing-pid')
                && $request->hasHeader('Authorization', 'Bearer test-token-value');
        });
    }

    public function test_full_sync_succeeds_against_simulated_authenticating_server(): void
    {
        [, $federation] = $this->makeAuthenticatedFederation('BEARER');

        $this->mock(GoogleSecretManagerService::class, function ($mock) {
            $mock->shouldReceive('getSecret')->andReturn(json_encode(['bearer_token' => 'correct-token']));
        });

        // The simulated server only accepts requests carrying the exact bearer
        // token above — it 401s the initial catalogue connection AND any
        // subsequent per-dataset lookup if either is missing the header. The
        // per-dataset response is a 404 so this test stays focused on the auth
        // gate rather than the metadata-translation/dataset-creation internals.
        $this->fakeAuthenticatingRemoteServer(
            authType: 'BEARER',
            expectedCredential: 'correct-token',
            catalogueItems: [['persistentId' => 'server-verified-pid', 'version' => '1.0']],
            datasetBodiesByPid: [],
        );

        (new ProcessFederation($federation))->handle();

        // Both the catalogue call and the per-dataset call must have carried
        // valid auth — if either had been sent without the header, the
        // simulated server would have 401'd it instead of responding 404.
        Http::assertSent(fn ($request) => $request->url() === self::BASE_URL . self::DATASETS_PATH
            && $request->hasHeader('Authorization', 'Bearer correct-token'));
        Http::assertSent(fn ($request) => str_contains($request->url(), '/server-verified-pid')
            && $request->hasHeader('Authorization', 'Bearer correct-token'));
    }

    public function test_initial_catalogue_connection_is_rejected_by_server_on_bad_bearer_auth(): void
    {
        [, $federation] = $this->makeAuthenticatedFederation('BEARER');

        // Secret store hands back a token that does NOT match what the
        // simulated server expects (e.g. a stale/rotated secret).
        $this->mock(GoogleSecretManagerService::class, function ($mock) {
            $mock->shouldReceive('getSecret')->andReturn(json_encode(['bearer_token' => 'stale-token']));
        });

        $this->fakeAuthenticatingRemoteServer(
            authType: 'BEARER',
            expectedCredential: 'correct-token',
            catalogueItems: [['persistentId' => 'server-verified-pid', 'version' => '1.0']],
        );

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/non-200 status 401/');

        try {
            (new ProcessFederation($federation))->handle();
        } finally {
            $this->assertDatabaseMissing('datasets', ['pid' => 'server-verified-pid']);
        }
    }

    public function test_full_sync_succeeds_against_simulated_server_with_api_key_auth(): void
    {
        [, $federation] = $this->makeAuthenticatedFederation('API_KEY');

        $this->mock(GoogleSecretManagerService::class, function ($mock) {
            $mock->shouldReceive('getSecret')->andReturn(json_encode(['api_key' => 'correct-api-key']));
        });

        // Same simulated auth gate as the bearer-token test, but checking the
        // 'apikey' header instead of 'Authorization' — this is what
        // determineAuthType() sends for API_KEY federations.
        $this->fakeAuthenticatingRemoteServer(
            authType: 'API_KEY',
            expectedCredential: 'correct-api-key',
            catalogueItems: [['persistentId' => 'server-verified-pid', 'version' => '1.0']],
            datasetBodiesByPid: [],
        );

        (new ProcessFederation($federation))->handle();

        Http::assertSent(fn ($request) => $request->url() === self::BASE_URL . self::DATASETS_PATH
            && $request->hasHeader('apikey', 'correct-api-key'));
        Http::assertSent(fn ($request) => str_contains($request->url(), '/server-verified-pid')
            && $request->hasHeader('apikey', 'correct-api-key'));
    }

    public function test_initial_catalogue_connection_is_rejected_by_server_on_bad_api_key_auth(): void
    {
        [, $federation] = $this->makeAuthenticatedFederation('API_KEY');

        // Secret store hands back an API key that does NOT match what the
        // simulated server expects.
        $this->mock(GoogleSecretManagerService::class, function ($mock) {
            $mock->shouldReceive('getSecret')->andReturn(json_encode(['api_key' => 'stale-api-key']));
        });

        $this->fakeAuthenticatingRemoteServer(
            authType: 'API_KEY',
            expectedCredential: 'correct-api-key',
            catalogueItems: [['persistentId' => 'server-verified-pid', 'version' => '1.0']],
        );

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/non-200 status 401/');

        try {
            (new ProcessFederation($federation))->handle();
        } finally {
            $this->assertDatabaseMissing('datasets', ['pid' => 'server-verified-pid']);
        }
    }

    public function test_gmi_dataset_from_another_team_is_never_archived(): void
    {
        [$team, $federation] = $this->makeFederation();
        $this->mockGsms();
        $otherTeam = Team::factory()->create();

        // "shared" keeps the remote non-empty so archiving runs
        $this->makeGmiDataset($team->id, 'shared-pid');

        // GMI dataset on a different team — must never be touched by this federation
        $otherTeamDataset = $this->makeGmiDataset($otherTeam->id, 'other-team-pid');

        Http::fake([
            $this->catalogueUrlPattern() => Http::response([
                'items' => [['persistentId' => 'shared-pid', 'version' => '1.0']],
            ], 200),
            $this->datasetUrlPattern('shared-pid') => Http::response([], 404),
        ]);

        (new ProcessFederation($federation))->handle();

        $this->assertSame(Dataset::STATUS_ACTIVE, $otherTeamDataset->fresh()->status);
    }

    private function makeTrait(): object
    {
        return new class () {
            use \App\Traits\GatewayMetadataIngestionTrait;
        };
    }

    public function test_create_federated_dataset_returns_true_and_records_history_on_success(): void
    {
        [$team, $federation] = $this->makeFederation();

        Http::fake([
            $this->datasetUrlPattern('new-pid') => Http::response($this->getMetadata(), 200),
        ]);

        $mockGmi = $this->createMock(GatewayMetadataIngestionService::class);
        $mockGmi->method('getTeam')->willReturn($team->id);

        $created = $this->makeTrait()->createFederatedDataset(
            $federation,
            'new-pid',
            ['persistentId' => 'new-pid', 'version' => '1.0'],
            $this->createMock(GoogleSecretManagerService::class),
            $mockGmi,
            'job-uuid-create-success',
            1,
            app(DatasetService::class),
        );

        $this->assertTrue($created);
        $this->assertDatabaseHas('federation_job_runs', [
            'pid' => 'new-pid',
            'job_uuid' => 'job-uuid-create-success',
            'status' => 1,
        ]);
    }

    public function test_create_federated_dataset_records_current_gwdm_version_on_its_version_row(): void
    {
        // Any non-default version exposes the bug; the column default is '2.0'.
        Config::set('metadata.GWDM.version', '2.2');
        Config::set('metadata.system_user_id', $this->currentUser['id']);

        [$team, $federation] = $this->makeFederation();

        // No 2.2 fixture exists; traser is mocked so the payload shape is irrelevant here.
        Http::fake([
            $this->datasetUrlPattern('gwdm-version-pid') => Http::response($this->getMetadataV2p1()['metadata'], 200),
        ]);

        $gmi = app(GatewayMetadataIngestionService::class);
        $gmi->setTeam($team->id);

        $created = $this->makeTrait()->createFederatedDataset(
            $federation,
            'gwdm-version-pid',
            ['persistentId' => 'gwdm-version-pid', 'version' => '1.0'],
            $this->createMock(GoogleSecretManagerService::class),
            $gmi,
            'job-uuid-gwdm-version',
            1,
            app(DatasetService::class),
        );

        $this->assertTrue($created);

        $version = Dataset::where('pid', 'gwdm-version-pid')->sole()
            ->versions()->sole();
        $envelope = json_decode($version->getRawOriginal('metadata'), true);

        $this->assertSame('2.2', $envelope['gwdmVersion']);
        $this->assertSame('2.2', $version->gwdm_version);
    }

    public function test_create_federated_dataset_returns_false_when_dataset_fetch_is_not_200(): void
    {
        [$team, $federation] = $this->makeFederation();

        Http::fake([
            $this->datasetUrlPattern('missing-pid') => Http::response([], 404),
        ]);

        $gmi = app(GatewayMetadataIngestionService::class);
        $gmi->setTeam($team->id);

        $created = $this->makeTrait()->createFederatedDataset(
            $federation,
            'missing-pid',
            ['persistentId' => 'missing-pid', 'version' => '1.0'],
            $this->createMock(GoogleSecretManagerService::class),
            $gmi,
            'job-uuid-create-404',
            1,
            app(DatasetService::class),
        );

        $this->assertFalse($created);
        $this->assertDatabaseMissing('datasets', ['pid' => 'missing-pid']);
        $this->assertDatabaseHas('federation_job_runs', [
            'pid' => 'missing-pid',
            'job_uuid' => 'job-uuid-create-404',
            'status' => 0,
        ]);
    }

    public function test_update_federated_dataset_returns_true_and_updates_on_version_change(): void
    {
        [$team, $federation] = $this->makeFederation();
        $dataset = $this->makeGmiDataset($team->id, 'existing-pid');
        DatasetVersion::create([
            'dataset_id' => $dataset->id,
            'metadata' => ['metadata' => ['required' => ['version' => '1.0']]],
            'version' => 1,
            'provider_team_id' => $team->id,
            'application_type' => 'dataset',
        ]);

        Http::fake([
            $this->datasetUrlPattern('existing-pid') => Http::response($this->getMetadata(), 200),
        ]);

        $gmi = app(GatewayMetadataIngestionService::class);
        $gmi->setTeam($team->id);

        $updated = $this->makeTrait()->updateFederatedDataset(
            $federation,
            'existing-pid',
            ['persistentId' => 'existing-pid', 'version' => '2.0'],
            $dataset,
            $this->createMock(GoogleSecretManagerService::class),
            $gmi,
            'job-uuid-update-success',
            1,
            app(DatasetService::class),
        );

        $this->assertTrue($updated);
        $this->assertDatabaseHas('federation_job_runs', [
            'pid' => 'existing-pid',
            'job_uuid' => 'job-uuid-update-success',
            'status' => 1,
        ]);
    }

    public function test_archive_federated_dataset_returns_true_when_local_dataset_found(): void
    {
        [$team] = $this->makeFederation();
        $dataset = $this->makeGmiDataset($team->id, 'to-archive-pid');

        $gmi = app(GatewayMetadataIngestionService::class);
        $gmi->setTeam($team->id);

        $archived = $this->makeTrait()->archiveFederatedDataset('to-archive-pid', $gmi);

        $this->assertTrue($archived);
        $this->assertSame(Dataset::STATUS_ARCHIVED, $dataset->fresh()->status);
    }

    public function test_archive_federated_dataset_returns_false_when_no_local_dataset_matches(): void
    {
        [$team] = $this->makeFederation();

        $gmi = app(GatewayMetadataIngestionService::class);
        $gmi->setTeam($team->id);

        $archived = $this->makeTrait()->archiveFederatedDataset('never-existed-pid', $gmi);

        $this->assertFalse($archived);
    }

    public function test_dispatches_a_batch_with_the_right_job_for_each_pid(): void
    {
        [$team, $federation] = $this->makeFederation();
        $this->mockGsms();

        $existing = $this->makeGmiDataset($team->id, 'to-update-pid');
        DatasetVersion::create([
            'dataset_id' => $existing->id,
            'metadata' => ['metadata' => ['required' => ['version' => '1.0']]],
            'version' => 1,
            'provider_team_id' => $team->id,
            'application_type' => 'dataset',
        ]);
        $this->makeGmiDataset($team->id, 'to-archive-pid');

        Http::fake([
            $this->catalogueUrlPattern() => Http::response([
                'items' => [
                    ['persistentId' => 'to-create-pid', 'version' => '1.0'],
                    ['persistentId' => 'to-update-pid', 'version' => '2.0'],
                ],
            ], 200),
        ]);

        Bus::fake();

        (new ProcessFederation($federation))->handle();

        Bus::assertBatched(function ($batch) {
            $byClass = collect($batch->jobs)->countBy(fn ($job) => $job::class);

            return $batch->jobs->count() === 3
                && $byClass->get(CreateFederatedDatasetJob::class) === 1
                && $byClass->get(UpdateFederatedDatasetJob::class) === 1
                && $byClass->get(ArchiveFederatedDatasetsChunk::class) === 1;
        });
    }

    public function test_current_batch_id_is_recorded_after_a_real_batch_is_dispatched(): void
    {
        [, $federation] = $this->makeFederation();
        $this->mockGsms();

        Http::fake([
            $this->catalogueUrlPattern() => Http::response([
                'items' => [['persistentId' => 'new-pid', 'version' => '1.0']],
            ], 200),
            $this->datasetUrlPattern('new-pid') => Http::response([], 404),
        ]);

        (new ProcessFederation($federation))->handle();

        $fresh = $federation->fresh();
        $this->assertNotNull($fresh->current_batch_id);
        $this->assertDatabaseHas('job_batches', ['id' => $fresh->current_batch_id]);
    }

    public function test_current_batch_id_stays_null_when_remote_returns_no_items(): void
    {
        [, $federation] = $this->makeFederation();
        $this->mockGsms();
        $this->fakeRemoteCatalogue([]);

        (new ProcessFederation($federation))->handle();

        $this->assertNull($federation->fresh()->current_batch_id);
    }

    public function test_a_later_run_that_dispatches_no_jobs_unlinks_the_previous_batch(): void
    {
        [, $federation] = $this->makeFederation();
        $federation->update(['current_batch_id' => 'previous-batch-id']);
        $this->mockGsms();
        $this->fakeRemoteCatalogue([]);

        (new ProcessFederation($federation))->handle();

        $this->assertNull($federation->fresh()->current_batch_id);
    }

    public function test_a_later_run_that_fails_before_dispatching_unlinks_the_previous_batch(): void
    {
        [, $federation] = $this->makeFederation();
        $federation->update(['current_batch_id' => 'previous-batch-id']);
        $this->mockGsms();

        Http::fake([
            $this->catalogueUrlPattern() => Http::response('upstream unavailable', 503),
        ]);

        try {
            (new ProcessFederation($federation))->handle();
            $this->fail('Expected the catalogue fetch to throw');
        } catch (\RuntimeException) {
        }

        $fresh = $federation->fresh();
        $this->assertTrue($fresh->is_running);
        $this->assertNull($fresh->current_batch_id);
    }

    public function test_create_dataset_endpoint_404_is_recorded_as_a_failed_run(): void
    {
        [, $federation] = $this->makeFederation();
        $this->mockGsms();

        Http::fake([
            $this->datasetUrlPattern('missing-pid') => Http::response('404 - not found', 404),
            $this->catalogueUrlPattern() => Http::response([
                'items' => [['persistentId' => 'missing-pid', 'version' => '1.0']],
            ], 200),
        ]);

        Event::fake([FederationProcessed::class]);

        $job = new ProcessFederation($federation);
        $job->handle();

        Event::assertNotDispatched(FederationProcessed::class);
        $this->assertTrue($federation->fresh()->error);
        $this->assertDatabaseHas('federation_job_runs', [
            'federation_id' => $federation->id,
            'job_uuid' => $job->jobUuid,
            'pid' => 'missing-pid',
            'status' => 0,
        ]);
    }

    public function test_update_dataset_endpoint_404_is_recorded_as_a_failed_run(): void
    {
        [$team, $federation] = $this->makeFederation();
        $this->mockGsms();

        $dataset = $this->makeGmiDataset($team->id, 'missing-pid');
        $this->makeVersion($dataset, $team->id, '1.0');

        Http::fake([
            $this->datasetUrlPattern('missing-pid') => Http::response('404 - not found', 404),
            $this->catalogueUrlPattern() => Http::response([
                'items' => [['persistentId' => 'missing-pid', 'version' => '2.0']],
            ], 200),
        ]);

        Event::fake([FederationProcessed::class]);

        $job = new ProcessFederation($federation);
        $job->handle();

        Event::assertNotDispatched(FederationProcessed::class);
        $this->assertTrue($federation->fresh()->error);
        $this->assertDatabaseHas('federation_job_runs', [
            'federation_id' => $federation->id,
            'job_uuid' => $job->jobUuid,
            'pid' => 'missing-pid',
            'status' => 0,
        ]);
    }

    public function test_run_with_no_dataset_changes_is_listed_as_successful_in_run_history(): void
    {
        [$team, $federation] = $this->makeFederation();
        $this->mockGsms();

        $dataset = $this->makeGmiDataset($team->id, 'unchanged-pid');
        DatasetVersion::create([
            'dataset_id' => $dataset->id,
            'metadata' => ['metadata' => ['required' => ['version' => '1.0']]],
            'version' => 1,
            'provider_team_id' => $team->id,
            'application_type' => 'dataset',
        ]);

        Http::fake([
            $this->catalogueUrlPattern() => Http::response([
                'items' => [['persistentId' => 'unchanged-pid', 'version' => '1.0']],
            ], 200),
            $this->datasetUrlPattern('unchanged-pid') => Http::response($this->getMetadata(), 200),
        ]);

        $job = new ProcessFederation($federation);
        $job->handle();

        $run = collect(app(FederationService::class)->history($federation->id, 10)->items())
            ->firstWhere('job_uuid', $job->jobUuid);

        $this->assertNotNull($run);
        $this->assertSame('success', $run['status']);
        $this->assertNotNull($run['started_at']);
        $this->assertNotNull($run['finished_at']);
        $this->assertSame([], $run['failed_datasets']);
    }

    public function test_failed_run_lists_only_its_failed_datasets_in_run_history(): void
    {
        [$team, $federation] = $this->makeFederation();
        $this->mockGsms();

        $dataset = $this->makeGmiDataset($team->id, 'missing-pid');
        $this->makeVersion($dataset, $team->id, '1.0');

        Http::fake([
            $this->datasetUrlPattern('missing-pid') => Http::response('404 - not found', 404),
            $this->catalogueUrlPattern() => Http::response([
                'items' => [['persistentId' => 'missing-pid', 'version' => '2.0']],
            ], 200),
        ]);

        $job = new ProcessFederation($federation);
        $job->handle();

        $run = collect(app(FederationService::class)->history($federation->id, 10)->items())
            ->firstWhere('job_uuid', $job->jobUuid);

        $this->assertSame('failed', $run['status']);
        $this->assertSame(['missing-pid'], array_column($run['failed_datasets'], 'pid'));
        $this->assertStringContainsString('Remote dataset endpoint returned status 404', $run['message']);
    }

    public function test_run_with_no_dataset_changes_reports_no_successes_to_the_notification_email(): void
    {
        [$team, $federation] = $this->makeFederation();
        $this->mockGsms();

        $dataset = $this->makeGmiDataset($team->id, 'unchanged-pid');
        $this->makeVersion($dataset, $team->id, '1.0');

        Http::fake([
            $this->catalogueUrlPattern() => Http::response([
                'items' => [['persistentId' => 'unchanged-pid', 'version' => '1.0']],
            ], 200),
            $this->datasetUrlPattern('unchanged-pid') => Http::response($this->getMetadata(), 200),
        ]);

        $job = new ProcessFederation($federation);
        $job->handle();

        $emailHistory = (new SendEmailCustomIntegration($federation->id, $job->jobUuid, 'success'))->getFederationHistory();

        $this->assertSame(0, $emailHistory['success_count']);
    }

    public function test_run_is_listed_as_in_progress_until_it_is_finalised(): void
    {
        [, $federation] = $this->makeFederation();
        $this->mockGsms();
        Bus::fake();

        Http::fake([
            $this->catalogueUrlPattern() => Http::response([
                'items' => [['persistentId' => 'pending-pid', 'version' => '1.0']],
            ], 200),
        ]);

        $job = new ProcessFederation($federation);
        $job->handle();

        $runStatus = fn () => collect(app(FederationService::class)->history($federation->id, 10)->items())
            ->firstWhere('job_uuid', $job->jobUuid)['status'] ?? null;

        $this->assertSame('in_progress', $runStatus());

        $this->makeTrait()->finaliseFederationRun($federation->id, $job->jobUuid);

        $this->assertSame('success', $runStatus());
    }

    public function test_run_against_an_empty_catalogue_is_listed_as_successful_in_run_history(): void
    {
        [, $federation] = $this->makeFederation();
        $this->mockGsms();
        $this->fakeRemoteCatalogue([]);

        $job = new ProcessFederation($federation);
        $job->handle();

        $this->assertSame('success', $this->runInHistory($federation, $job->jobUuid)['status']);
    }

    public function test_run_cancelled_by_disabling_the_integration_is_listed_as_failed_in_run_history(): void
    {
        [, $federation] = $this->makeFederation();
        $this->mockGsms();
        Bus::fake();
        Http::fake([
            $this->catalogueUrlPattern() => Http::response([
                'items' => [['persistentId' => 'pending-pid', 'version' => '1.0']],
            ], 200),
        ]);

        $job = new ProcessFederation($federation);
        $job->handle();
        $this->makeTrait()->finaliseFederationRun($federation->id, $job->jobUuid, batchCancelled: true);

        $run = $this->runInHistory($federation, $job->jobUuid);
        $this->assertSame('failed', $run['status']);
        $this->assertSame('Stopped because the integration was disabled', $run['message']);
    }

    public function test_run_that_fails_as_a_whole_is_listed_as_failed_in_run_history(): void
    {
        [, $federation] = $this->makeFederation();
        $this->mockGsms();
        Http::fake([
            $this->catalogueUrlPattern() => Http::response('upstream unavailable', 503),
        ]);

        $job = new ProcessFederation($federation);

        try {
            $job->handle();
            $this->fail('Expected the catalogue fetch to throw');
        } catch (\RuntimeException $e) {
            FederationProcessingFailed::dispatch($federation, $e, $job->jobUuid);
        }

        $run = $this->runInHistory($federation, $job->jobUuid);
        $this->assertSame('failed', $run['status']);
        $this->assertStringContainsString('non-200 status 503', $run['message']);
    }

    public function test_stuck_run_closed_by_reconciliation_is_listed_as_failed_in_run_history(): void
    {
        [, $federation] = $this->makeFederation();
        $this->mockGsms();
        Queue::fake();
        Http::fake([
            $this->catalogueUrlPattern() => Http::response([
                'items' => [['persistentId' => 'stuck-pid', 'version' => '1.0']],
            ], 200),
        ]);

        $job = new ProcessFederation($federation);
        $job->handle();

        DB::table('job_batches')
            ->where('id', $federation->fresh()->current_batch_id)
            ->update(['pending_jobs' => 1, 'failed_jobs' => 1]);

        $this->makeTrait()->reconcileStuckFederationRuns();

        $this->assertSame('failed', $this->runInHistory($federation, $job->jobUuid)['status']);
    }

    public function test_a_run_cannot_be_recorded_as_started_twice(): void
    {
        [$team, $federation] = $this->makeFederation();

        FederationJobRun::startRun($team->id, $federation->id, 'job-uuid-started-once');

        $this->expectException(QueryException::class);

        FederationJobRun::startRun($team->id, $federation->id, 'job-uuid-started-once');
    }

    private function runInHistory(Federation $federation, string $jobUuid): ?array
    {
        return collect(app(FederationService::class)->history($federation->id, 10)->items())
            ->firstWhere('job_uuid', $jobUuid);
    }

    public function test_finalising_a_successful_run_twice_sends_one_success_notification(): void
    {
        [, $federation] = $this->makeFederation();
        $federation->update(['is_running' => true]);

        Event::fake([FederationProcessed::class]);

        $this->makeTrait()->finaliseFederationRun($federation->id, 'job-uuid-twice');
        $this->makeTrait()->finaliseFederationRun($federation->id, 'job-uuid-twice');

        Event::assertDispatchedTimes(FederationProcessed::class, 1);
        $this->assertFalse($federation->fresh()->is_running);
    }

    public function test_finalising_a_run_that_has_already_ended_changes_nothing(): void
    {
        [, $federation] = $this->makeFederation();
        $federation->update(['is_running' => false, 'error' => false, 'error_text' => null]);

        Event::fake([FederationProcessed::class]);

        $this->makeTrait()->finaliseFederationRun($federation->id, 'job-uuid-late', batchHadFailures: true);
        $this->makeTrait()->finaliseFederationRun($federation->id, 'job-uuid-late');

        Event::assertNotDispatched(FederationProcessed::class);
        $fresh = $federation->fresh();
        $this->assertFalse($fresh->error);
        $this->assertNull($fresh->error_text);
    }

    public function test_finalising_a_cancelled_run_ends_it_without_a_success_notification(): void
    {
        [, $federation] = $this->makeFederation();
        $federation->update(['is_running' => true, 'error' => false, 'error_text' => null]);

        Event::fake([FederationProcessed::class]);

        $this->makeTrait()->finaliseFederationRun($federation->id, 'job-uuid-cancelled', batchCancelled: true);

        Event::assertNotDispatched(FederationProcessed::class);
        $fresh = $federation->fresh();
        $this->assertFalse($fresh->is_running);
        $this->assertFalse($fresh->error);
    }
}
