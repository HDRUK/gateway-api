<?php

namespace Tests\Feature;

use App\Jobs\CreateFederatedDatasetJob;
use App\Models\Dataset;
use App\Models\DatasetVersion;
use App\Models\DatasetVersionHasSpatialCoverage;
use App\Models\Federation;
use App\Models\Team;
use App\Models\TeamHasFederation;
use App\Models\User;
use Config;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;
use Tests\Traits\MockExternalApis;

class FederatedDatasetCreateTest extends TestCase
{
    use MockExternalApis {
        setUp as commonSetUp;
    }

    private const BASE_URL = 'https://test-federation.example.com';
    private const PID = 'remote-pid';

    private User $systemUser;

    public function setUp(): void
    {
        $this->commonSetUp();

        Dataset::flushEventListeners();
        DatasetVersion::flushEventListeners();

        $this->systemUser = User::factory()->create();
        Config::set('metadata.system_user_id', $this->systemUser->id);
    }

    public function test_a_federated_create_adds_an_active_dataset_to_the_federation_s_team(): void
    {
        $team = Team::factory()->create();

        $dataset = $this->federateNewDataset($team, $this->remoteMetadata());

        $this->assertSame($team->id, (int) $dataset->team_id);
        $this->assertSame(Dataset::STATUS_ACTIVE, $dataset->status);
        $this->assertSame(Dataset::ORIGIN_GMI, $dataset->create_origin);
        $this->assertSame($this->systemUser->id, (int) $dataset->user_id);
    }

    public function test_a_federated_create_identifies_the_new_dataset_and_keeps_the_remote_version(): void
    {
        $dataset = $this->federateNewDataset(Team::factory()->create(), $this->remoteMetadata());

        $required = $this->storedEnvelope($dataset)['metadata']['required'];
        $this->assertSame((string) $dataset->id, $required['gatewayId']);
        $this->assertSame(self::PID, $required['gatewayPid']);
        $this->assertSame($this->remoteMetadata()['required']['version'], $required['version']);
    }

    public function test_a_federated_create_keeps_the_publisher_it_was_sent(): void
    {
        $remote = $this->remoteMetadata();
        $remote['summary']['publisher'] = ['gatewayId' => 'remote-publisher', 'name' => 'Remote Publisher'];

        $dataset = $this->federateNewDataset(Team::factory()->create(), $remote);

        $this->assertSame($remote['summary']['publisher'], $this->storedEnvelope($dataset)['metadata']['summary']['publisher']);
    }

    public function test_a_federated_create_stores_the_dataset_as_submitted(): void
    {
        $dataset = $this->federateNewDataset(Team::factory()->create(), $this->remoteMetadata());

        $this->assertSame($this->remoteMetadata()['summary'], $this->storedEnvelope($dataset)['original_metadata']['summary']);
    }

    public function test_a_federated_create_maps_its_spatial_coverage(): void
    {
        $dataset = $this->federateNewDataset(Team::factory()->create(), $this->remoteMetadata());

        $versionId = DatasetVersion::where('dataset_id', $dataset->id)->sole()->id;
        $this->assertTrue(DatasetVersionHasSpatialCoverage::where('dataset_version_id', $versionId)->exists());
    }

    public function test_a_federated_create_records_the_system_user_as_the_saver(): void
    {
        $dataset = $this->federateNewDataset(Team::factory()->create(), $this->remoteMetadata());

        $version = DatasetVersion::where('dataset_id', $dataset->id)->sole();
        $this->assertSame($this->systemUser->id, (int) $version->user_id);
        $this->assertSame(Dataset::ORIGIN_GMI, $version->origin->value);
    }

    private function federateNewDataset(Team $team, array $remoteMetadata): Dataset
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
        TeamHasFederation::create(['team_id' => $team->id, 'federation_id' => $federation->id]);

        Http::fake([self::BASE_URL . '/datasets/' . self::PID . '*' => Http::response($remoteMetadata, 200)]);

        app()->call([
            new CreateFederatedDatasetJob($federation, self::PID, ['persistentId' => self::PID, 'version' => '1.0.0'], 'job-uuid', 1),
            'handle',
        ]);

        return Dataset::where('pid', self::PID)->sole();
    }

    private function remoteMetadata(): array
    {
        return $this->getMetadata()['metadata'];
    }

    private function storedEnvelope(Dataset $dataset): array
    {
        return DatasetVersion::where('dataset_id', $dataset->id)->sole()->metadata;
    }
}
