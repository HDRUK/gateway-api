<?php

namespace Tests\Feature;

use App\Jobs\CreateFederatedDatasetJob;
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

class FederatedDatasetSourceSchemaTest extends TestCase
{
    use MockExternalApis {
        setUp as commonSetUp;
    }

    private const BASE_URL = 'https://test-federation.example.com';
    private const PID = 'remote-pid';
    private const DECLARED_HDRUK = 'https://raw.githubusercontent.com/HDRUK/schemata/master/hdr_schemata/models/HDRUK/4.1.0/schema.json';

    public function setUp(): void
    {
        $this->commonSetUp();

        Dataset::flushEventListeners();
        DatasetVersion::flushEventListeners();

        Config::set('metadata.system_user_id', User::factory()->create()->id);
    }

    public function test_a_federated_create_records_the_schema_its_catalogue_entry_declares(): void
    {
        $versionId = $this->federateNewDataset(['@schema' => self::DECLARED_HDRUK]);

        $this->assertSourceSchema($versionId, 'HDRUK', '4.1.0');
    }

    public function test_a_federated_create_records_no_schema_when_its_catalogue_entry_declares_none(): void
    {
        $versionId = $this->federateNewDataset([]);

        $this->assertSourceSchema($versionId, null, null);
    }

    public function test_a_federated_update_records_the_schema_its_catalogue_entry_declares(): void
    {
        $versionId = $this->federateChangedDataset(['@schema' => self::DECLARED_HDRUK]);

        $this->assertSourceSchema($versionId, 'HDRUK', '4.1.0');
    }

    public function test_a_federated_update_records_no_schema_when_its_catalogue_entry_declares_none(): void
    {
        $versionId = $this->federateChangedDataset([]);

        $this->assertSourceSchema($versionId, null, null);
    }

    private function federateNewDataset(array $declaration): int
    {
        $federation = $this->federationForTeam(Team::factory()->create());

        app()->call([
            new CreateFederatedDatasetJob($federation, self::PID, $this->catalogueEntry('1.0.0', $declaration), 'job-uuid', 1),
            'handle',
        ]);

        return DatasetVersion::where('dataset_id', Dataset::where('pid', self::PID)->sole()->id)->sole()->id;
    }

    private function federateChangedDataset(array $declaration): int
    {
        $team = Team::factory()->create();
        $federation = $this->federationForTeam($team);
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

        app()->call([
            new UpdateFederatedDatasetJob($federation, self::PID, $this->catalogueEntry('2.0.0', $declaration), $dataset, 'job-uuid', 1),
            'handle',
        ]);

        return $version->id;
    }

    private function federationForTeam(Team $team): Federation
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

        Http::fake([self::BASE_URL . '/datasets/' . self::PID . '*' => Http::response($this->getMetadata()['metadata'], 200)]);

        return $federation;
    }

    private function catalogueEntry(string $version, array $declaration): array
    {
        return ['persistentId' => self::PID, 'version' => $version, ...$declaration];
    }

    private function assertSourceSchema(int $versionId, ?string $model, ?string $version): void
    {
        $row = DatasetVersion::findOrFail($versionId);
        $this->assertSame([$model, $version], [$row->source_schema_model, $row->source_schema_version]);
    }
}
