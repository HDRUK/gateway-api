<?php

namespace Tests\Feature\V2;

use App\Models\Dataset;
use App\Models\DatasetVersion;
use App\Models\Team;
use App\Models\User;
use Config;
use Tests\TestCase;
use Tests\Traits\Authorization;
use Tests\Traits\MockExternalApis;

class DatasetCreateTest extends TestCase
{
    use Authorization;
    use MockExternalApis {
        setUp as commonSetUp;
    }

    public function setUp(): void
    {
        $this->commonSetUp();

        Dataset::flushEventListeners();
        DatasetVersion::flushEventListeners();
    }

    public function test_a_team_dataset_create_keeps_the_publisher_it_was_sent(): void
    {
        $team = Team::factory()->create();
        $publisher = Team::factory()->create();
        $sent = ['gatewayId' => $publisher->pid, 'name' => $publisher->name, 'rorId' => 'https://ror.org/000000000'];

        $dataset = $this->createThroughTeam($team, $this->metadataPublishedBy($sent));

        $this->assertSame($sent, $this->storedGwdm($dataset)['summary']['publisher']);
    }

    public function test_a_dataset_create_keeps_the_publisher_it_was_sent(): void
    {
        $team = Team::factory()->create();
        $publisher = Team::factory()->create();
        $sent = ['gatewayId' => $publisher->pid, 'name' => $publisher->name, 'rorId' => 'https://ror.org/000000000'];

        $dataset = $this->createThroughIntegrator($team, $this->metadataPublishedBy($sent));

        $this->assertSame($sent, $this->storedGwdm($dataset)['summary']['publisher']);
    }

    public function test_a_team_dataset_create_keeps_an_empty_version_it_was_sent(): void
    {
        $dataset = $this->createThroughTeam(Team::factory()->create(), $this->metadataVersioned(null));

        $required = $this->storedGwdm($dataset)['required'];
        $this->assertArrayHasKey('version', $required);
        $this->assertNull($required['version']);
    }

    public function test_a_dataset_create_keeps_an_empty_version_it_was_sent(): void
    {
        $dataset = $this->createThroughIntegrator(Team::factory()->create(), $this->metadataVersioned(null));

        $required = $this->storedGwdm($dataset)['required'];
        $this->assertArrayHasKey('version', $required);
        $this->assertNull($required['version']);
    }

    public function test_a_team_dataset_create_identifies_the_new_dataset_in_its_required_block(): void
    {
        $dataset = $this->createThroughTeam(Team::factory()->create(), $this->metadataVersioned('2.3.0'));

        $required = $this->storedGwdm($dataset)['required'];
        $this->assertSame((string) $dataset->id, $required['gatewayId']);
        $this->assertSame($dataset->pid, $required['gatewayPid']);
        $this->assertSame('2.3.0', $required['version']);
        $this->assertSame([[
            'url' => Config::get('gateway.gateway_url') . '/dataset/' . $dataset->id . '?version=1.0.0',
            'version' => '1.0.0',
        ]], $required['revisions']);
    }

    public function test_a_team_dataset_create_records_who_saved_it(): void
    {
        $dataset = $this->createThroughTeam(Team::factory()->create(), $this->getMetadata());

        $version = DatasetVersion::where('dataset_id', $dataset->id)->sole();
        $this->assertSame($this->signedInUserId(), (int) $version->user_id);
        $this->assertSame(Dataset::ORIGIN_MANUAL, $version->origin->value);
    }

    public function test_a_dataset_create_records_who_saved_it(): void
    {
        $dataset = $this->createThroughIntegrator(Team::factory()->create(), $this->getMetadata());

        $version = DatasetVersion::where('dataset_id', $dataset->id)->sole();
        $this->assertSame($this->signedInUserId(), (int) $version->user_id);
        $this->assertSame(Dataset::ORIGIN_MANUAL, $version->origin->value);
    }

    public function test_a_dataset_create_records_the_signed_in_user_not_the_user_it_was_sent(): void
    {
        $team = Team::factory()->create();
        $otherUser = User::factory()->create();

        $response = $this->json('POST', '/api/v2/datasets', [
            ...$this->createBody($team, $this->getMetadata()),
            'user_id' => $otherUser->id,
        ], $this->header);
        $response->assertStatus(Config::get('statuscodes.STATUS_CREATED.code'));

        $version = DatasetVersion::where('dataset_id', $response->json('data'))->sole();
        $this->assertSame($this->signedInUserId(), (int) $version->user_id);
    }

    public function test_a_team_dataset_create_maps_its_spatial_coverage(): void
    {
        $metadata = $this->getMetadata();
        $metadata['metadata']['coverage']['spatial'] = 'Scotland';

        $dataset = $this->createThroughTeam(Team::factory()->create(), $metadata);

        $this->assertSame(['Scotland'], collect($dataset->allSpatialCoverages)->pluck('region')->all());
    }

    public function test_a_team_dataset_create_that_leaves_out_cohort_discovery_leaves_it_off(): void
    {
        $dataset = $this->createThroughTeam(Team::factory()->create(), $this->getMetadata());

        $this->assertFalse((bool) $dataset->is_cohort_discovery);
    }

    public function test_a_team_dataset_create_without_a_title_is_refused(): void
    {
        $team = Team::factory()->create();
        $metadata = $this->getMetadata();
        unset($metadata['metadata']['summary']['title']);

        $this->json('POST', '/api/v2/teams/' . $team->id . '/datasets', $this->createBody($team, $metadata), $this->header)
            ->assertStatus(400)
            ->assertExactJson(['message' => 'Title is required to save a dataset']);

        $this->assertSame(0, Dataset::where('team_id', $team->id)->count());
    }

    public function test_a_team_dataset_create_that_cannot_be_translated_is_refused_with_the_reason(): void
    {
        $team = Team::factory()->create();
        $this->traserUntranslatable = [Config::get('metadata.GWDM.name')];

        $this->json('POST', '/api/v2/teams/' . $team->id . '/datasets', $this->createBody($team, $this->getMetadata()), $this->header)
            ->assertStatus(400)
            ->assertExactJson([
                'message' => 'metadata is in an unknown format and cannot be processed',
                'details' => [
                    'traser_message' => 'translation failed',
                    'wasTranslated' => false,
                    'metadata' => null,
                    'statusCode' => 400,
                ],
            ]);

        $this->assertSame(0, Dataset::where('team_id', $team->id)->count());
    }

    private function createThroughTeam(Team $team, array $metadata): Dataset
    {
        $response = $this->json('POST', '/api/v2/teams/' . $team->id . '/datasets', $this->createBody($team, $metadata), $this->header);
        $response->assertStatus(Config::get('statuscodes.STATUS_CREATED.code'));

        return Dataset::findOrFail($response->json('data'));
    }

    private function createThroughIntegrator(Team $team, array $metadata): Dataset
    {
        $response = $this->json('POST', '/api/v2/datasets', $this->createBody($team, $metadata), $this->header);
        $response->assertStatus(Config::get('statuscodes.STATUS_CREATED.code'));

        return Dataset::findOrFail($response->json('data'));
    }

    private function createBody(Team $team, array $metadata): array
    {
        return [
            'team_id' => $team->id,
            'user_id' => $this->signedInUserId(),
            'metadata' => $metadata,
            'create_origin' => Dataset::ORIGIN_MANUAL,
            'status' => Dataset::STATUS_ACTIVE,
        ];
    }

    private function metadataPublishedBy(array $publisher): array
    {
        $metadata = $this->getMetadata();
        $metadata['metadata']['summary']['publisher'] = $publisher;

        return $metadata;
    }

    private function metadataVersioned(?string $version): array
    {
        $metadata = $this->getMetadata();
        $metadata['metadata']['required']['version'] = $version;

        return $metadata;
    }

    private function storedGwdm(Dataset $dataset): array
    {
        return DatasetVersion::where('dataset_id', $dataset->id)->sole()->metadata['metadata'];
    }

    private function signedInUserId(): int
    {
        return (int) $this->getUserFromJwt($this->getAuthorisationJwt())['id'];
    }
}
