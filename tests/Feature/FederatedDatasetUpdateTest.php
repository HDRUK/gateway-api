<?php

namespace Tests\Feature;

use App\Jobs\UpdateFederatedDatasetJob;
use App\Models\Dataset;
use App\Models\DatasetVersion;
use App\Models\Federation;
use App\Models\Team;
use App\Models\TeamHasFederation;
use App\Models\User;
use Config;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;
use Tests\Traits\MockExternalApis;

class FederatedDatasetUpdateTest extends TestCase
{
    use MockExternalApis {
        setUp as commonSetUp;
    }

    private const BASE_URL = 'https://test-federation.example.com';
    private const PID = 'remote-pid';

    public function setUp(): void
    {
        $this->commonSetUp();

        Dataset::flushEventListeners();
        DatasetVersion::flushEventListeners();

        Config::set('metadata.system_user_id', User::factory()->create()->id);
    }

    public function test_a_federated_update_stores_the_dataset_as_submitted(): void
    {
        $submitted = $this->getMetadata()['metadata'];

        $versionId = $this->federateChangedDataset($submitted);

        $this->assertSame($submitted, DatasetVersion::findOrFail($versionId)->metadata['original_metadata']);
    }

    private function federateChangedDataset(array $remoteMetadata): int
    {
        $team = Team::factory()->create();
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

        $dataset = Dataset::create([
            'user_id' => Config::get('metadata.system_user_id'),
            'pid' => self::PID,
            'team_id' => $team->id,
            'create_origin' => Dataset::ORIGIN_GMI,
            'status' => Dataset::STATUS_ACTIVE,
        ]);
        $version = DatasetVersion::create([
            'dataset_id' => $dataset->id,
            'metadata' => ['metadata' => ['required' => ['version' => '1.0.0']]],
            'version' => 1,
        ]);

        Http::fake([self::BASE_URL . '/datasets/' . self::PID . '*' => Http::response($remoteMetadata, 200)]);

        app()->call([
            new UpdateFederatedDatasetJob($federation, self::PID, ['persistentId' => self::PID, 'version' => '2.0.0'], $dataset, 'job-uuid', 1),
            'handle',
        ]);

        return $version->id;
    }
}
