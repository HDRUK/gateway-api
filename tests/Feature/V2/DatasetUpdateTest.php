<?php

namespace Tests\Feature\V2;

use App\Models\Dataset;
use App\Models\DatasetVersion;
use App\Models\Team;
use Config;
use Tests\TestCase;
use Tests\Traits\Authorization;
use Tests\Traits\MockExternalApis;

class DatasetUpdateTest extends TestCase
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

    public function test_a_dataset_update_that_leaves_out_cohort_discovery_turns_it_off(): void
    {
        $team = Team::factory()->create();
        $dataset = $this->publishedDataset($team, ['is_cohort_discovery' => true]);

        $this->json('PUT', '/api/v2/datasets/' . $dataset->id, $this->updateBody(['team_id' => $team->id]), $this->header)
            ->assertStatus(Config::get('statuscodes.STATUS_OK.code'));

        $this->assertFalse((bool) $dataset->fresh()->is_cohort_discovery);
    }

    public function test_a_team_dataset_update_that_leaves_out_cohort_discovery_turns_it_off(): void
    {
        $team = Team::factory()->create();
        $dataset = $this->publishedDataset($team, ['is_cohort_discovery' => true]);

        $this->json('PUT', '/api/v2/teams/' . $team->id . '/datasets/' . $dataset->id, $this->updateBody(), $this->header)
            ->assertStatus(Config::get('statuscodes.STATUS_OK.code'));

        $this->assertFalse((bool) $dataset->fresh()->is_cohort_discovery);
    }

    public function test_a_dataset_update_naming_another_team_moves_the_dataset_to_that_team(): void
    {
        $team = Team::factory()->create();
        $otherTeam = Team::factory()->create();
        $dataset = $this->publishedDataset($team, ['is_cohort_discovery' => true]);

        $this->json('PUT', '/api/v2/datasets/' . $dataset->id, $this->updateBody(['team_id' => $otherTeam->id]), $this->header)
            ->assertStatus(Config::get('statuscodes.STATUS_OK.code'));

        $this->assertSame($otherTeam->id, (int) $dataset->fresh()->team_id);
    }

    public function test_a_team_dataset_update_made_through_another_teams_address_moves_the_dataset_to_that_team(): void
    {
        $team = Team::factory()->create();
        $otherTeam = Team::factory()->create();
        $dataset = $this->publishedDataset($team, ['is_cohort_discovery' => true]);

        $this->json('PUT', '/api/v2/teams/' . $otherTeam->id . '/datasets/' . $dataset->id, $this->updateBody(), $this->header)
            ->assertStatus(Config::get('statuscodes.STATUS_OK.code'));

        $this->assertSame($otherTeam->id, (int) $dataset->fresh()->team_id);
    }

    public function test_a_dataset_update_stores_the_version_and_revisions_it_sends(): void
    {
        $team = Team::factory()->create();
        $dataset = $this->publishedDataset($team);
        $metadata = $this->getMetadata();
        $metadata['metadata']['required']['version'] = '1.4.1';
        $metadata['metadata']['required']['revisions'] = [['version' => '1.4.0', 'url' => 'https://example.com/datasets/1.4.0']];

        $this->json('PUT', '/api/v2/datasets/' . $dataset->id, $this->updateBody(['team_id' => $team->id, 'metadata' => $metadata]), $this->header)
            ->assertStatus(Config::get('statuscodes.STATUS_OK.code'));

        $stored = DatasetVersion::where('dataset_id', $dataset->id)->sole()->metadata['metadata']['required'];
        $this->assertSame('1.4.1', $stored['version']);
        $this->assertSame([['version' => '1.4.0', 'url' => 'https://example.com/datasets/1.4.0']], $stored['revisions']);
    }

    public function test_a_team_dataset_update_that_cannot_be_translated_is_refused_with_the_reason(): void
    {
        $team = Team::factory()->create();
        $dataset = $this->publishedDataset($team);
        $this->traserUntranslatable = [Config::get('metadata.GWDM.name')];

        $this->json('PUT', '/api/v2/teams/' . $team->id . '/datasets/' . $dataset->id, $this->updateBody(), $this->header)
            ->assertStatus(400)
            ->assertExactJson([
                'message' => 'metadata is in an unknown format and cannot be processed.',
                'details' => [
                    'traser_message' => 'translation failed',
                    'wasTranslated' => false,
                    'metadata' => null,
                    'statusCode' => 400,
                ],
            ]);
    }

    public function test_a_dataset_update_that_cannot_be_translated_is_refused(): void
    {
        $team = Team::factory()->create();
        $dataset = $this->publishedDataset($team);
        $this->traserUntranslatable = [Config::get('metadata.GWDM.name')];

        $this->json('PUT', '/api/v2/datasets/' . $dataset->id, $this->updateBody(['team_id' => $team->id]), $this->header)
            ->assertStatus(400)
            ->assertExactJson(['message' => 'metadata is in an unknown format and cannot be processed']);
    }

    public function test_the_form_reopens_a_draft_it_saved_with_what_it_sent(): void
    {
        $team = Team::factory()->create();
        $dataset = $this->publishedDataset($team);
        $sent = $this->getMetadata()['metadata'];
        $sent['summary']['title'] = 'Edited in the form';

        $this->json('PUT', '/api/v2/teams/' . $team->id . '/datasets/' . $dataset->id, $this->updateBody([
            'metadata' => ['schemaModel' => 'HDRUK', 'schemaVersion' => '4.1.0', 'metadata' => $sent],
            'status' => Dataset::STATUS_DRAFT,
        ]), $this->header)->assertStatus(Config::get('statuscodes.STATUS_OK.code'));

        $reopened = $this->json('GET', '/api/v2/teams/' . $team->id . '/datasets/' . $dataset->id, [], $this->header);

        $reopened->assertStatus(Config::get('statuscodes.STATUS_OK.code'));
        $this->assertSame($sent, $reopened->json('data.versions.0.metadata.original_metadata'));
    }

    public function test_saving_a_published_dataset_as_a_draft_overwrites_its_one_version(): void
    {
        $team = Team::factory()->create();
        $dataset = $this->publishedDataset($team);
        $firstPublished = DatasetVersion::where('dataset_id', $dataset->id)->sole()->active_date;
        $metadata = $this->getMetadata();
        $metadata['metadata']['summary']['title'] = 'Back to draft';

        $this->json('PUT', '/api/v2/teams/' . $team->id . '/datasets/' . $dataset->id, $this->updateBody([
            'metadata' => $metadata,
            'status' => Dataset::STATUS_DRAFT,
        ]), $this->header)->assertStatus(Config::get('statuscodes.STATUS_OK.code'));

        $version = DatasetVersion::where('dataset_id', $dataset->id)->sole();
        $this->assertSame(Dataset::STATUS_DRAFT, $dataset->fresh()->status);
        $this->assertSame('Back to draft', $version->title);
        $this->assertEquals($firstPublished, $version->active_date);
    }

    public function test_re_saving_a_published_dataset_keeps_the_date_it_was_first_published(): void
    {
        $team = Team::factory()->create();
        $dataset = $this->publishedDataset($team);
        $firstPublished = DatasetVersion::where('dataset_id', $dataset->id)->sole()->active_date;
        $this->travel(2)->days();

        $this->json('PUT', '/api/v2/datasets/' . $dataset->id, $this->updateBody(['team_id' => $team->id]), $this->header)
            ->assertStatus(Config::get('statuscodes.STATUS_OK.code'));

        $this->assertEquals($firstPublished, DatasetVersion::where('dataset_id', $dataset->id)->sole()->active_date);
    }

    public function test_a_dataset_update_keeps_the_coverage_the_dataset_was_created_with(): void
    {
        $team = Team::factory()->create();
        $dataset = $this->publishedDataset($team, ['metadata' => $this->metadataCovering('England')]);

        $this->json('PUT', '/api/v2/datasets/' . $dataset->id, $this->updateBody([
            'team_id' => $team->id,
            'metadata' => $this->metadataCovering('Scotland'),
        ]), $this->header)->assertStatus(Config::get('statuscodes.STATUS_OK.code'));

        $this->assertSame(['England'], $this->coveredRegions($dataset));
    }

    public function test_a_team_dataset_update_keeps_the_coverage_the_dataset_was_created_with(): void
    {
        $team = Team::factory()->create();
        $dataset = $this->publishedDataset($team, ['metadata' => $this->metadataCovering('England')]);

        $this->json('PUT', '/api/v2/teams/' . $team->id . '/datasets/' . $dataset->id, $this->updateBody([
            'metadata' => $this->metadataCovering('Scotland'),
        ]), $this->header)->assertStatus(Config::get('statuscodes.STATUS_OK.code'));

        $this->assertSame(['England'], $this->coveredRegions($dataset));
    }

    private function metadataCovering(string $spatial): array
    {
        $metadata = $this->getMetadata();
        $metadata['metadata']['coverage']['spatial'] = $spatial;

        return $metadata;
    }

    private function coveredRegions(Dataset $dataset): array
    {
        return collect($dataset->fresh()->allSpatialCoverages)->pluck('region')->all();
    }

    private function publishedDataset(Team $team, array $overrides = []): Dataset
    {
        $response = $this->json(
            'POST',
            '/api/v2/datasets',
            [
                'team_id' => $team->id,
                'user_id' => $this->signedInUserId(),
                'metadata' => $this->getMetadata(),
                'create_origin' => Dataset::ORIGIN_MANUAL,
                'status' => Dataset::STATUS_ACTIVE,
                ...$overrides,
            ],
            $this->header,
        );
        $response->assertStatus(Config::get('statuscodes.STATUS_CREATED.code'));

        return Dataset::findOrFail($response->json('data'));
    }

    private function updateBody(array $overrides = []): array
    {
        return [
            'user_id' => $this->signedInUserId(),
            'metadata' => $this->getMetadata(),
            'create_origin' => Dataset::ORIGIN_MANUAL,
            'status' => Dataset::STATUS_ACTIVE,
            ...$overrides,
        ];
    }

    private function signedInUserId(): int
    {
        return (int) $this->getUserFromJwt($this->getAuthorisationJwt())['id'];
    }
}
