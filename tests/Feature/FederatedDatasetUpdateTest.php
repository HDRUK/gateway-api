<?php

namespace Tests\Feature;

use App\Jobs\LinkageExtraction;
use App\Jobs\TermExtraction;
use App\Jobs\UpdateFederatedDatasetJob;
use App\Models\Dataset;
use App\Models\DatasetVersion;
use App\Models\Federation;
use App\Models\Team;
use App\Models\TeamHasFederation;
use App\Models\User;
use Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;
use Tests\Traits\MockExternalApis;

class FederatedDatasetUpdateTest extends TestCase
{
    use MockExternalApis {
        setUp as commonSetUp;
    }

    private const BASE_URL = 'https://test-federation.example.com';
    private const PID = 'remote-pid';
    private const LOCAL_METADATA = ['metadata' => ['required' => ['version' => '1.0.0']]];

    private User $systemUser;

    public function setUp(): void
    {
        $this->commonSetUp();

        Dataset::flushEventListeners();
        DatasetVersion::flushEventListeners();

        $this->systemUser = User::factory()->create();
        Config::set('metadata.system_user_id', $this->systemUser->id);
    }

    public function test_a_federated_update_stores_the_dataset_as_submitted(): void
    {
        $submitted = $this->remoteMetadata();

        $version = $this->federateChangedDataset($this->localDataset(), $submitted);

        $this->assertSame($submitted, $version->metadata['original_metadata']);
    }

    public function test_a_federated_update_records_the_system_user_as_the_saver(): void
    {
        $version = $this->federateChangedDataset($this->localDataset(), $this->remoteMetadata());

        $this->assertSame($this->systemUser->id, (int) $version->user_id);
        $this->assertSame(Dataset::ORIGIN_GMI, $version->origin?->value);
    }

    public function test_a_federated_update_of_an_active_dataset_queues_linkage_and_term_extraction(): void
    {
        Config::set('ted.enabled', true);
        Queue::fake();

        $this->federateChangedDataset($this->localDataset(), $this->remoteMetadata());

        Queue::assertPushed(LinkageExtraction::class);
        Queue::assertPushed(TermExtraction::class);
    }

    public function test_a_federated_update_keeps_the_dataset_s_status_team_and_cohort_discovery_setting(): void
    {
        $dataset = $this->localDataset(status: Dataset::STATUS_DRAFT, isCohortDiscovery: true);

        $this->federateChangedDataset($dataset, $this->remoteMetadata());

        $dataset->refresh();
        $this->assertSame(Dataset::STATUS_DRAFT, $dataset->status);
        $this->assertTrue((bool) $dataset->is_cohort_discovery);
        $this->assertSame(Dataset::ORIGIN_GMI, $dataset->create_origin);
    }

    public function test_a_federated_update_of_a_draft_is_still_validated(): void
    {
        $this->traserRejectsValidatedInput = true;

        $version = $this->federateChangedDataset($this->localDataset(status: Dataset::STATUS_DRAFT), $this->remoteMetadata());

        $this->assertSame(self::LOCAL_METADATA, $version->metadata);
    }

    public function test_a_federated_update_keeps_the_date_the_version_was_first_published(): void
    {
        $dataset = $this->localDataset(activeDate: '2026-11-20 09:00:00');

        $version = $this->federateChangedDataset($dataset, $this->remoteMetadata());

        $this->assertSame('2026-11-20 09:00:00', (string) $version->active_date);
    }

    private function localDataset(
        string $status = Dataset::STATUS_ACTIVE,
        bool $isCohortDiscovery = false,
        ?string $activeDate = null,
    ): Dataset {
        $team = Team::factory()->create();

        $dataset = Dataset::create([
            'user_id' => $this->systemUser->id,
            'pid' => self::PID,
            'team_id' => $team->id,
            'create_origin' => Dataset::ORIGIN_GMI,
            'status' => $status,
            'is_cohort_discovery' => $isCohortDiscovery,
        ]);
        DatasetVersion::create([
            'dataset_id' => $dataset->id,
            'metadata' => self::LOCAL_METADATA,
            'version' => 1,
            'active_date' => $activeDate,
        ]);

        return $dataset;
    }

    private function federateChangedDataset(Dataset $dataset, array $remoteMetadata): DatasetVersion
    {
        $federation = Federation::factory()->create([
            'auth_type' => 'NO_AUTH',
            'endpoint_baseurl' => self::BASE_URL,
            'endpoint_datasets' => '/datasets',
            'endpoint_dataset' => '/datasets/{id}',
            'enabled' => true,
            'tested' => true,
            'is_running' => false,
        ]);
        TeamHasFederation::create(['team_id' => $dataset->team_id, 'federation_id' => $federation->id]);

        Http::fake([self::BASE_URL . '/datasets/' . self::PID . '*' => Http::response($remoteMetadata, 200)]);

        app()->call([
            new UpdateFederatedDatasetJob($federation, self::PID, ['persistentId' => self::PID, 'version' => '2.0.0'], $dataset, 'job-uuid', 1),
            'handle',
        ]);

        return DatasetVersion::where('dataset_id', $dataset->id)->sole();
    }

    private function remoteMetadata(): array
    {
        return $this->getMetadata()['metadata'];
    }
}
