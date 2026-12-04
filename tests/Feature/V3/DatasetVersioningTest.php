<?php

namespace Tests\Feature\V3;

use Config;
use Tests\TestCase;
use App\Models\Dataset;
use App\Models\DatasetVersion;
use App\Models\TeamHasUser;
use App\Services\DatasetService;
use App\Http\Enums\TeamMemberOf;
use Tests\Traits\Authorization;
use Tests\Traits\MockExternalApis;

/**
 * Tests for delta-based metadata versioning (GAT-7181).
 *
 * Strategy:
 *  - v1 is a full base snapshot (patch = null).
 *  - v2–v9 are deltas (patch = RFC 6902 array, metadata = reduced envelope).
 *  - v10 is a materialised full snapshot again (patch = null).
 *
 * The tests exercise:
 *  1. Correct RFC 6902 patch content when a single field changes.
 *  2. Version list endpoint returns the right set of rows.
 *  3. Version reconstruction endpoint correctly rebuilds full GWDM metadata
 *     for any version (v1 snapshot, v2 delta, v3 delta after two edits).
 *  4. The 10th version materialises as a full snapshot (patch = null).
 */
class DatasetVersioningTest extends TestCase
{
    use Authorization;
    use MockExternalApis {
        setUp as commonSetUp;
    }

    public const TEST_URL_DATASET    = '/api/v2/datasets';
    public const TEST_URL_DATASET_V3 = '/api/v3/datasets';
    public const TEST_URL_TEAM = '/api/v1/teams';
    public const TEST_URL_NOTIFICATION = '/api/v1/notifications';
    public const TEST_URL_USER = '/api/v1/users';

    protected $metadata;

    public function setUp(): void
    {
        $this->commonSetUp();
        Config::set('metadata.version_history', true);

        Dataset::flushEventListeners();
        DatasetVersion::flushEventListeners();

        $this->metadata = $this->getMetadata();
    }

    // -------------------------------------------------------------------------
    // Test 1 — Patch content for a single-field change
    // -------------------------------------------------------------------------

    /**
     * When only `summary.title` is changed on the first update, the v2 delta
     * row's patch must contain exactly one RFC 6902 "replace" operation targeting
     * the title path.
     */
    public function test_delta_patch_contains_replace_operation_for_changed_field(): void
    {
        [$teamId, $userId] = $this->createTeamAndUser();

        $originalTitle = $this->metadata['metadata']['summary']['title'];

        // Create dataset (v1 — base snapshot)
        $datasetId = $this->createDataset($teamId, $userId, $this->metadata);

        // Update with only the title changed (v2 — first delta)
        $updatedMetadata = $this->metadata;
        $updatedMetadata['metadata']['summary']['title'] = 'Patched Title v2';

        $response = $this->json(
            'PUT',
            self::TEST_URL_DATASET_V3 . '/' . $datasetId,
            [
                'team_id' => $teamId,
                'user_id' => $userId,
                'metadata' => $updatedMetadata,
                'create_origin' => Dataset::ORIGIN_MANUAL,
                'status' => Dataset::STATUS_ACTIVE,
            ],
            $this->header,
        );

        $response->assertStatus(Config::get('statuscodes.STATUS_OK.code'));

        $dsv = DatasetVersion::where('dataset_id', $datasetId)->orderBy('version')->get();
        $this->assertCount(2, $dsv, 'Expected exactly two version rows (v1 snapshot + v2 delta)');

        $v1 = $dsv[0];
        $v2 = $dsv[1];

        // v1 is a full snapshot — patch must be null
        $this->assertNull($v1->patch, 'v1 base snapshot must have patch = null');

        // v2 must be a delta — patch must not be null
        $this->assertNotNull($v2->patch, 'v2 delta must have a patch');

        // The patch must be a non-empty array (RFC 6902 operations)
        $this->assertIsArray($v2->patch);
        $this->assertNotEmpty($v2->patch);

        // Find the operation that targets the title field.
        // The GWDM summary.title lives at the JSON path /summary/title inside the
        // GWDM metadata object (DatasetService diffs the inner GWDM object).
        $titleOp = null;
        foreach ($v2->patch as $op) {
            if (($op['path'] ?? '') === '/summary/title' && ($op['op'] ?? '') === 'replace') {
                $titleOp = $op;
                break;
            }
        }

        $this->assertNotNull(
            $titleOp,
            'v2 patch must contain a "replace" operation for /summary/title. Actual patch: ' .
            json_encode($v2->patch)
        );

        $this->assertEquals('Patched Title v2', $titleOp['value'] ?? null);
    }

    // -------------------------------------------------------------------------
    // Test 2 — Version list endpoint
    // -------------------------------------------------------------------------

    /**
     * GET /api/v2/datasets/{id}/versions must return one entry per stored version
     * with at minimum: id, version, title, created_at fields.
     */
    public function test_list_versions_returns_all_stored_versions(): void
    {
        [$teamId, $userId] = $this->createTeamAndUser();

        $datasetId = $this->createDataset($teamId, $userId, $this->metadata);

        // Apply two more updates so we have 3 versions
        foreach (['Title v2', 'Title v3'] as $newTitle) {
            $updated = $this->metadata;
            $updated['metadata']['summary']['title'] = $newTitle;
            $this->json(
                'PUT',
                self::TEST_URL_DATASET_V3 . '/' . $datasetId,
                [
                    'team_id' => $teamId,
                    'user_id' => $userId,
                    'metadata' => $updated,
                    'create_origin' => Dataset::ORIGIN_MANUAL,
                    'status' => Dataset::STATUS_ACTIVE,
                ],
                $this->header,
            )->assertStatus(Config::get('statuscodes.STATUS_OK.code'));
        }

        // Unauthenticated GET (active dataset endpoint is public)
        $response = $this->json('GET', self::TEST_URL_DATASET_V3 . '/' . $datasetId . '/versions');
        $response->assertStatus(Config::get('statuscodes.STATUS_OK.code'));

        $data = $response->decodeResponseJson()['data'] ?? [];
        $this->assertCount(3, $data, 'Three version entries expected (v1, v2, v3)');

        $versionNumbers = array_column($data, 'version');
        $this->assertContains(1, $versionNumbers);
        $this->assertContains(2, $versionNumbers);
        $this->assertContains(3, $versionNumbers);

        // Each entry must expose at least these fields
        foreach ($data as $entry) {
            $this->assertArrayHasKey('id', $entry);
            $this->assertArrayHasKey('version', $entry);
            $this->assertArrayHasKey('title', $entry);
            $this->assertArrayHasKey('created_at', $entry);
        }
    }

    // -------------------------------------------------------------------------
    // Test 3 — Version reconstruction (rollup)
    // -------------------------------------------------------------------------

    /**
     * GET /api/v2/datasets/{id}/version/{version} must reconstruct the correct
     * full GWDM metadata at every version, whether it is a base snapshot or a
     * delta that requires replaying patches.
     *
     * Scenario:
     *   v1 — created with original title
     *   v2 — title changed to "Title v2"
     *   v3 — title changed to "Title v3", abstract also changed
     *
     * We then assert:
     *   GET …/version/1 → title = original
     *   GET …/version/2 → title = "Title v2"
     *   GET …/version/3 → title = "Title v3", abstract = updated value
     */
    public function test_version_reconstruction_returns_correct_metadata_at_each_version(): void
    {
        [$teamId, $userId] = $this->createTeamAndUser();

        $originalTitle    = $this->metadata['metadata']['summary']['title'];
        $originalAbstract = $this->metadata['metadata']['summary']['abstract'] ?? null;

        // v1 — base snapshot
        $datasetId = $this->createDataset($teamId, $userId, $this->metadata);

        // v2 — title only changed
        $v2Metadata = $this->metadata;
        $v2Metadata['metadata']['summary']['title'] = 'Title v2';
        $this->json(
            'PUT',
            self::TEST_URL_DATASET_V3 . '/' . $datasetId,
            [
                'team_id' => $teamId,
                'user_id' => $userId,
                'metadata' => $v2Metadata,
                'create_origin' => Dataset::ORIGIN_MANUAL,
                'status' => Dataset::STATUS_ACTIVE,
            ],
            $this->header,
        )->assertStatus(Config::get('statuscodes.STATUS_OK.code'));

        // v3 — title and abstract changed
        $v3Metadata = $this->metadata;
        $v3Metadata['metadata']['summary']['title']    = 'Title v3';
        $v3Metadata['metadata']['summary']['abstract'] = 'Updated abstract for v3';
        $this->json(
            'PUT',
            self::TEST_URL_DATASET_V3 . '/' . $datasetId,
            [
                'team_id' => $teamId,
                'user_id' => $userId,
                'metadata' => $v3Metadata,
                'create_origin' => Dataset::ORIGIN_MANUAL,
                'status' => Dataset::STATUS_ACTIVE,
            ],
            $this->header,
        )->assertStatus(Config::get('statuscodes.STATUS_OK.code'));

        $this->assertCount(
            3,
            DatasetVersion::where('dataset_id', $datasetId)->get(),
            'Three version rows must exist before reconstruction tests'
        );

        // Response shape: {"message":"success","data":{"gwdmVersion":"2.0","metadata":{...}}}
        // The inner GWDM object is at data.metadata, not data.metadata.metadata.

        // --- Reconstruct v1 ---
        $respV1 = $this->json('GET', self::TEST_URL_DATASET_V3 . '/' . $datasetId . '/version/1');
        $respV1->assertStatus(Config::get('statuscodes.STATUS_OK.code'));
        $gwdmV1 = $respV1->decodeResponseJson()['data']['metadata'] ?? null;
        $this->assertNotNull($gwdmV1, 'v1 response must contain a GWDM metadata object');
        $this->assertEquals($originalTitle, $gwdmV1['summary']['title'] ?? null, 'v1 title must match original');

        // --- Reconstruct v2 (one delta replayed) ---
        $respV2 = $this->json('GET', self::TEST_URL_DATASET_V3 . '/' . $datasetId . '/version/2');
        $respV2->assertStatus(Config::get('statuscodes.STATUS_OK.code'));
        $gwdmV2 = $respV2->decodeResponseJson()['data']['metadata'] ?? null;
        $this->assertNotNull($gwdmV2, 'v2 response must contain a GWDM metadata object');
        $this->assertEquals('Title v2', $gwdmV2['summary']['title'] ?? null, 'v2 title must be "Title v2"');

        // --- Reconstruct v3 (two deltas replayed from v1 snapshot) ---
        $respV3 = $this->json('GET', self::TEST_URL_DATASET_V3 . '/' . $datasetId . '/version/3');
        $respV3->assertStatus(Config::get('statuscodes.STATUS_OK.code'));
        $gwdmV3 = $respV3->decodeResponseJson()['data']['metadata'] ?? null;
        $this->assertNotNull($gwdmV3, 'v3 response must contain a GWDM metadata object');
        $this->assertEquals('Title v3', $gwdmV3['summary']['title'] ?? null, 'v3 title must be "Title v3"');
        $this->assertEquals('Updated abstract for v3', $gwdmV3['summary']['abstract'] ?? null, 'v3 abstract must be updated value');
    }

    /**
     * Requesting a version that does not exist must return 404.
     */
    public function test_show_version_returns_404_for_nonexistent_version(): void
    {
        [$teamId, $userId] = $this->createTeamAndUser();
        $datasetId = $this->createDataset($teamId, $userId, $this->metadata);

        $response = $this->json('GET', self::TEST_URL_DATASET_V3 . '/' . $datasetId . '/version/99');
        $response->assertStatus(Config::get('statuscodes.STATUS_NOT_FOUND.code'));
    }

    public function test_update_without_a_status_is_rejected(): void
    {
        [$teamId, $userId] = $this->createTeamAndUser();
        $datasetId = $this->createDataset($teamId, $userId, $this->metadata);

        $this->json(
            'PUT',
            self::TEST_URL_DATASET_V3 . '/' . $datasetId,
            [
                'user_id' => $userId,
                'metadata' => $this->metadata,
                'create_origin' => Dataset::ORIGIN_MANUAL,
            ],
            $this->header,
        )->assertStatus(Config::get('statuscodes.STATUS_BAD_REQUEST.code'));

        $this->assertSame(1, DatasetVersion::where('dataset_id', $datasetId)->count());
    }

    public function test_draft_saves_of_a_never_published_dataset_replace_its_only_version(): void
    {
        [$teamId, $userId] = $this->createTeamAndUser();
        $datasetId = $this->createDataset($teamId, $userId, $this->metadata, Dataset::STATUS_DRAFT);

        $this->saveViaV3($datasetId, $userId, 'Draft one', Dataset::STATUS_DRAFT);
        $this->saveViaV3($datasetId, $userId, 'Draft two', Dataset::STATUS_DRAFT);
        $this->saveViaV3($datasetId, $userId, 'Draft three', Dataset::STATUS_DRAFT);

        $this->assertSame(1, DatasetVersion::where('dataset_id', $datasetId)->count());
        $this->assertNull($this->versionRow($datasetId, 1)->active_date);
        $this->assertSame('Draft three', $this->reconstructedTitle($datasetId, 1));
    }

    public function test_first_publish_keeps_the_draft_version_number_and_marks_it_published(): void
    {
        [$teamId, $userId] = $this->createTeamAndUser();
        $datasetId = $this->createDataset($teamId, $userId, $this->metadata, Dataset::STATUS_DRAFT);

        $this->saveViaV3($datasetId, $userId, 'Published title', Dataset::STATUS_ACTIVE);

        $this->assertSame(1, DatasetVersion::where('dataset_id', $datasetId)->count());
        $this->assertNotNull($this->versionRow($datasetId, 1)->active_date);
        $this->assertSame('Published title', $this->reconstructedTitle($datasetId, 1));
    }

    public function test_draft_edits_of_a_published_dataset_share_one_working_version_and_leave_the_published_one_alone(): void
    {
        [$teamId, $userId] = $this->createTeamAndUser();
        $datasetId = $this->createDataset($teamId, $userId, $this->metadata);
        $publishedBefore = $this->versionRow($datasetId, 1)->getAttributes();

        $this->saveViaV3($datasetId, $userId, 'Working copy one', Dataset::STATUS_DRAFT);
        $this->saveViaV3($datasetId, $userId, 'Working copy two', Dataset::STATUS_DRAFT);

        $this->assertSame(2, DatasetVersion::where('dataset_id', $datasetId)->count());
        $this->assertNull($this->versionRow($datasetId, 2)->active_date);
        $this->assertSame('Working copy two', $this->reconstructedTitle($datasetId, 2));
        $this->assertSame($publishedBefore, $this->versionRow($datasetId, 1)->getAttributes());

        $this->saveViaV3($datasetId, $userId, 'Republished', Dataset::STATUS_ACTIVE);

        $this->assertSame(2, DatasetVersion::where('dataset_id', $datasetId)->count());
        $this->assertNotNull($this->versionRow($datasetId, 2)->active_date);
        $this->assertSame('Republished', $this->reconstructedTitle($datasetId, 2));
    }

    public function test_replacing_a_working_version_diffs_against_the_published_one_before_it(): void
    {
        [$teamId, $userId] = $this->createTeamAndUser();
        $datasetId = $this->createDataset($teamId, $userId, $this->metadata);
        $this->saveViaV3($datasetId, $userId, 'Published v2', Dataset::STATUS_ACTIVE);
        $this->saveViaV3($datasetId, $userId, 'Published v3', Dataset::STATUS_ACTIVE);

        $this->saveViaV3($datasetId, $userId, 'Working A', Dataset::STATUS_DRAFT);
        $this->saveViaV3($datasetId, $userId, 'Working B', Dataset::STATUS_DRAFT);

        $this->assertNotNull($this->versionRow($datasetId, 4)->patch);
        $this->assertSame('Working B', $this->reconstructedTitle($datasetId, 4));
        $this->assertSame('Published v3', $this->reconstructedTitle($datasetId, 3));
    }

    public function test_history_of_a_published_dataset_being_edited_lists_only_published_versions(): void
    {
        [$teamId, $userId] = $this->createTeamAndUser();
        $datasetId = $this->createDataset($teamId, $userId, $this->metadata);
        $this->saveViaV3($datasetId, $userId, 'Working copy', Dataset::STATUS_DRAFT);

        $this->assertSame([1], $this->listedVersionNumbers($datasetId));
        $this->json('GET', self::TEST_URL_DATASET_V3 . '/' . $datasetId . '/version/2')
            ->assertStatus(Config::get('statuscodes.STATUS_NOT_FOUND.code'));

        $this->saveViaV3($datasetId, $userId, 'Republished', Dataset::STATUS_ACTIVE);

        $this->assertSame([1, 2], $this->listedVersionNumbers($datasetId));
        $this->json('GET', self::TEST_URL_DATASET_V3 . '/' . $datasetId . '/version/2')
            ->assertStatus(Config::get('statuscodes.STATUS_OK.code'));
    }

    public function test_history_of_a_never_published_dataset_is_empty(): void
    {
        [$teamId, $userId] = $this->createTeamAndUser();
        $datasetId = $this->createDataset($teamId, $userId, $this->metadata, Dataset::STATUS_DRAFT);

        $this->assertSame([], $this->listedVersionNumbers($datasetId));
        $this->json('GET', self::TEST_URL_DATASET_V3 . '/' . $datasetId . '/version/1')
            ->assertStatus(Config::get('statuscodes.STATUS_NOT_FOUND.code'));
    }

    public function test_versions_after_a_replaced_one_rebuild_from_its_final_content(): void
    {
        [$teamId, $userId] = $this->createTeamAndUser();
        $datasetId = $this->createDataset($teamId, $userId, $this->metadata);
        $fixtureAbstract = $this->metadata['metadata']['summary']['abstract'];

        $this->saveViaV3($datasetId, $userId, 'Working', Dataset::STATUS_DRAFT, 'Working abstract');
        $this->saveViaV3($datasetId, $userId, 'Published v2', Dataset::STATUS_ACTIVE, 'Final abstract');
        $this->saveViaV3($datasetId, $userId, 'Published v3', Dataset::STATUS_ACTIVE);

        $v2 = app(DatasetService::class)->getReconstructedMetadataEnvelope($datasetId, 2, false)['metadata']['summary'];
        $v3 = app(DatasetService::class)->getReconstructedMetadataEnvelope($datasetId, 3, false)['metadata']['summary'];

        $this->assertSame(3, DatasetVersion::where('dataset_id', $datasetId)->count());
        $this->assertSame(['Published v2', 'Final abstract'], [$v2['title'], $v2['abstract']]);
        $this->assertSame(['Published v3', $fixtureAbstract], [$v3['title'], $v3['abstract']]);
    }

    public function test_replacing_a_working_version_keeps_its_row(): void
    {
        [$teamId, $userId] = $this->createTeamAndUser();
        $datasetId = $this->createDataset($teamId, $userId, $this->metadata, Dataset::STATUS_DRAFT);
        $rowId = $this->versionRow($datasetId, 1)->id;

        $this->saveViaV3($datasetId, $userId, 'Replaced', Dataset::STATUS_DRAFT);

        $this->assertSame(1, DatasetVersion::where('dataset_id', $datasetId)->count());
        $this->assertSame($rowId, $this->versionRow($datasetId, 1)->id);
    }

    public function test_archived_saves_add_one_unpublished_version_and_then_replace_it(): void
    {
        [$teamId, $userId] = $this->createTeamAndUser();
        $datasetId = $this->createDataset($teamId, $userId, $this->metadata);

        $this->saveViaV3($datasetId, $userId, 'Archived A', Dataset::STATUS_ARCHIVED);
        $this->saveViaV3($datasetId, $userId, 'Archived B', Dataset::STATUS_ARCHIVED);

        $this->assertSame(2, DatasetVersion::where('dataset_id', $datasetId)->count());
        $this->assertNull($this->versionRow($datasetId, 2)->active_date);
        $this->assertSame('Archived B', $this->reconstructedTitle($datasetId, 2));
    }

    public function test_a_replaced_tenth_version_stays_a_full_copy(): void
    {
        [$teamId, $userId] = $this->createTeamAndUser();
        $datasetId = $this->createDataset($teamId, $userId, $this->metadata);
        for ($version = 2; $version <= 9; $version++) {
            $this->saveViaV3($datasetId, $userId, "Published v{$version}", Dataset::STATUS_ACTIVE);
        }

        $this->saveViaV3($datasetId, $userId, 'Working A', Dataset::STATUS_DRAFT);
        $this->saveViaV3($datasetId, $userId, 'Working B', Dataset::STATUS_DRAFT);

        $this->assertSame(10, DatasetVersion::where('dataset_id', $datasetId)->count());
        $this->assertNull($this->versionRow($datasetId, 10)->patch);
        $this->assertSame('Working B', $this->reconstructedTitle($datasetId, 10));
    }

    public function test_update_without_cohort_discovery_keeps_the_current_setting(): void
    {
        [$teamId, $userId] = $this->createTeamAndUser();
        $datasetId = $this->createDataset($teamId, $userId, $this->metadata);
        Dataset::findOrFail($datasetId)->update(['is_cohort_discovery' => true]);

        $response = $this->json(
            'PUT',
            self::TEST_URL_DATASET_V3 . '/' . $datasetId,
            [
                'user_id' => $userId,
                'metadata' => $this->metadata,
                'create_origin' => Dataset::ORIGIN_MANUAL,
                'status' => Dataset::STATUS_ACTIVE,
            ],
            $this->header,
        );

        $response->assertStatus(Config::get('statuscodes.STATUS_OK.code'));
        $this->assertTrue((bool) Dataset::findOrFail($datasetId)->is_cohort_discovery);
    }

    public function test_non_admin_update_cannot_change_cohort_discovery(): void
    {
        [$teamId, $userId] = $this->createTeamAndUser();
        $datasetId = $this->createDataset($teamId, $userId, $this->metadata);
        Dataset::findOrFail($datasetId)->update(['is_cohort_discovery' => true]);
        $metadataManagerHeader = $this->metadataManagerHeaderForTeam($teamId);

        $response = $this->json(
            'PUT',
            self::TEST_URL_DATASET_V3 . '/' . $datasetId,
            [
                'user_id' => $userId,
                'metadata' => $this->metadata,
                'create_origin' => Dataset::ORIGIN_MANUAL,
                'status' => Dataset::STATUS_ACTIVE,
                'is_cohort_discovery' => false,
            ],
            $metadataManagerHeader,
        );

        $response->assertStatus(Config::get('statuscodes.STATUS_OK.code'));
        $this->assertTrue((bool) Dataset::findOrFail($datasetId)->is_cohort_discovery);
    }

    public function test_admin_update_can_change_cohort_discovery(): void
    {
        [$teamId, $userId] = $this->createTeamAndUser();
        $datasetId = $this->createDataset($teamId, $userId, $this->metadata);
        Dataset::findOrFail($datasetId)->update(['is_cohort_discovery' => true]);

        $response = $this->json(
            'PUT',
            self::TEST_URL_DATASET_V3 . '/' . $datasetId,
            [
                'user_id' => $userId,
                'metadata' => $this->metadata,
                'create_origin' => Dataset::ORIGIN_MANUAL,
                'status' => Dataset::STATUS_ACTIVE,
                'is_cohort_discovery' => false,
            ],
            $this->header,
        );

        $response->assertStatus(Config::get('statuscodes.STATUS_OK.code'));
        $this->assertFalse((bool) Dataset::findOrFail($datasetId)->is_cohort_discovery);
    }

    public function test_update_returns_404_for_nonexistent_dataset(): void
    {
        [, $userId] = $this->createTeamAndUser();
        $missingDatasetId = Dataset::withTrashed()->max('id') + 1;

        $response = $this->json(
            'PUT',
            self::TEST_URL_DATASET_V3 . '/' . $missingDatasetId,
            [
                'user_id' => $userId,
                'metadata' => $this->metadata,
                'create_origin' => Dataset::ORIGIN_MANUAL,
                'status' => Dataset::STATUS_ACTIVE,
            ],
            $this->header,
        );

        $response->assertStatus(Config::get('statuscodes.STATUS_NOT_FOUND.code'));
        $response->assertJson(['message' => 'Dataset not found']);
    }

    public function test_update_does_not_move_dataset_to_the_team_named_in_the_body(): void
    {
        [$owningTeamId, $userId] = $this->createTeamAndUser();
        [$otherTeamId] = $this->createTeamAndUser();
        $datasetId = $this->createDataset($owningTeamId, $userId, $this->metadata);

        $response = $this->json(
            'PUT',
            self::TEST_URL_DATASET_V3 . '/' . $datasetId,
            [
                'team_id' => $otherTeamId,
                'user_id' => $userId,
                'metadata' => $this->metadata,
                'create_origin' => Dataset::ORIGIN_MANUAL,
                'status' => Dataset::STATUS_ACTIVE,
            ],
            $this->header,
        );

        $response->assertStatus(Config::get('statuscodes.STATUS_OK.code'));
        $this->assertSame($owningTeamId, Dataset::findOrFail($datasetId)->team_id);
    }

    public function test_update_without_a_team_in_the_body_keeps_the_dataset_team(): void
    {
        [$owningTeamId, $userId] = $this->createTeamAndUser();
        $datasetId = $this->createDataset($owningTeamId, $userId, $this->metadata);

        $response = $this->json(
            'PUT',
            self::TEST_URL_DATASET_V3 . '/' . $datasetId,
            [
                'user_id' => $userId,
                'metadata' => $this->metadata,
                'create_origin' => Dataset::ORIGIN_MANUAL,
                'status' => Dataset::STATUS_ACTIVE,
            ],
            $this->header,
        );

        $response->assertStatus(Config::get('statuscodes.STATUS_OK.code'));
        $this->assertSame($owningTeamId, Dataset::findOrFail($datasetId)->team_id);
    }

    // -------------------------------------------------------------------------
    // Test 4 — 10th version materialises as a full snapshot
    // -------------------------------------------------------------------------

    /**
     * After 9 delta updates the 10th version row must have patch = null
     * (materialised full snapshot), capping reconstruction cost at ≤9 deltas.
     */
    public function test_tenth_version_is_materialised_snapshot(): void
    {
        [$teamId, $userId] = $this->createTeamAndUser();
        $datasetId = $this->createDataset($teamId, $userId, $this->metadata);

        // Perform 9 further updates (total 10 versions: v1 base + v2–v10)
        for ($i = 2; $i <= 10; $i++) {
            $updated = $this->metadata;
            $updated['metadata']['summary']['title'] = "Title iteration {$i}";
            $this->json(
                'PUT',
                self::TEST_URL_DATASET_V3 . '/' . $datasetId,
                [
                    'team_id' => $teamId,
                    'user_id' => $userId,
                    'metadata' => $updated,
                    'create_origin' => Dataset::ORIGIN_MANUAL,
                    'status' => Dataset::STATUS_ACTIVE,
                ],
                $this->header,
            )->assertStatus(Config::get('statuscodes.STATUS_OK.code'));
        }

        $versions = DatasetVersion::where('dataset_id', $datasetId)
            ->orderBy('version')
            ->get();

        $this->assertCount(10, $versions, 'Ten version rows must exist after 9 updates');

        $v10 = $versions->firstWhere('version', 10);
        $this->assertNotNull($v10, 'v10 row must exist');

        // v10 is a materialised snapshot — patch must be null
        $this->assertNull(
            $v10->patch,
            'v10 (every 10th version) must be a materialised full snapshot with patch = null'
        );

        // Confirm intermediate versions (v2–v9) are all deltas
        for ($v = 2; $v <= 9; $v++) {
            $row = $versions->firstWhere('version', $v);
            $this->assertNotNull($row, "v{$v} row must exist");
            $this->assertNotNull($row->patch, "v{$v} must be a delta (patch not null)");
        }

        // Also verify v10 can be correctly reconstructed via the API
        $resp = $this->json('GET', self::TEST_URL_DATASET_V3 . '/' . $datasetId . '/version/10');
        $resp->assertStatus(Config::get('statuscodes.STATUS_OK.code'));
        $gwdm = $resp->decodeResponseJson()['data']['metadata'] ?? null;
        $this->assertNotNull($gwdm);
        $this->assertEquals('Title iteration 10', $gwdm['summary']['title'] ?? null);
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    /**
     * Create a notification, team, and user in one call.
     * Returns [$teamId, $userId].
     */
    private function metadataManagerHeaderForTeam(int $teamId): array
    {
        $this->authorisationUser(false);
        $jwt = $this->getAuthorisationJwt(false);
        $metadataManager = $this->getUserFromJwt($jwt);

        TeamHasUser::create([
            'team_id' => $teamId,
            'user_id' => (int) $metadataManager['id'],
        ]);

        $this->json(
            'POST',
            self::TEST_URL_TEAM . '/' . $teamId . '/users',
            [
                'userId' => $metadataManager['id'],
                'roles' => ['custodian.metadata.manager'],
            ],
            $this->header,
        )->assertStatus(Config::get('statuscodes.STATUS_CREATED.code'));

        return [
            'Accept' => 'application/json',
            'Authorization' => 'Bearer ' . $jwt,
        ];
    }

    private function createTeamAndUser(): array
    {
        $notificationId = $this->createNotification();
        $teamId = $this->createTeam([], [$notificationId]);
        $userId = $this->createUser();
        return [$teamId, $userId];
    }

    /**
     * POST /api/v2/datasets and return the new dataset ID.
     */
    private function saveViaV3(int $datasetId, int $userId, string $title, string $status, ?string $abstract = null): void
    {
        $metadata = $this->metadata;
        $metadata['metadata']['summary']['title'] = $title;
        if ($abstract !== null) {
            $metadata['metadata']['summary']['abstract'] = $abstract;
        }

        $this->json(
            'PUT',
            self::TEST_URL_DATASET_V3 . '/' . $datasetId,
            [
                'user_id' => $userId,
                'metadata' => $metadata,
                'create_origin' => Dataset::ORIGIN_MANUAL,
                'status' => $status,
            ],
            $this->header,
        )->assertStatus(Config::get('statuscodes.STATUS_OK.code'));
    }

    /**
     * @return list<int>
     */
    private function listedVersionNumbers(int $datasetId): array
    {
        $response = $this->json('GET', self::TEST_URL_DATASET_V3 . '/' . $datasetId . '/versions');
        $response->assertStatus(Config::get('statuscodes.STATUS_OK.code'));

        return array_column($response->json('data'), 'version');
    }

    private function versionRow(int $datasetId, int $version): DatasetVersion
    {
        return DatasetVersion::where('dataset_id', $datasetId)->where('version', $version)->firstOrFail();
    }

    private function reconstructedTitle(int $datasetId, int $version): ?string
    {
        $envelope = app(DatasetService::class)->getReconstructedMetadataEnvelope($datasetId, $version, false);

        return $envelope['metadata']['summary']['title'] ?? null;
    }

    private function createDataset(int $teamId, int $userId, array $metadata, string $status = Dataset::STATUS_ACTIVE): int
    {
        $response = $this->json(
            'POST',
            self::TEST_URL_DATASET,
            [
                'team_id' => $teamId,
                'user_id' => $userId,
                'metadata' => $metadata,
                'create_origin' => Dataset::ORIGIN_MANUAL,
                'status' => $status,
            ],
            $this->header,
        );
        $response->assertStatus(Config::get('statuscodes.STATUS_CREATED.code'));
        return $response->decodeResponseJson()['data'];
    }

    private function createNotification(): int
    {
        $response = $this->json(
            'POST',
            self::TEST_URL_NOTIFICATION,
            [
                'notification_type' => 'applicationSubmitted',
                'message' => 'Some message here',
                'email' => null,
                'user_id' => 3,
                'opt_in' => 1,
                'enabled' => 1,
            ],
            $this->header,
        );
        return $response->decodeResponseJson()['data'];
    }

    private function createTeam(array $userIds, array $notificationIds): int
    {
        $response = $this->json(
            'POST',
            self::TEST_URL_TEAM,
            [
                'name' => 'Team Versioning ' . fake()->regexify('[A-Z]{5}[0-4]{1}'),
                'enabled' => 1,
                'allows_messaging' => 1,
                'workflow_enabled' => 1,
                'access_requests_management' => 1,
                'uses_5_safes' => 1,
                'is_admin' => 1,
                'member_of' => fake()->randomElement([
                    TeamMemberOf::ALLIANCE,
                    TeamMemberOf::HUB,
                    TeamMemberOf::OTHER,
                    TeamMemberOf::NCS,
                ]),
                'contact_point' => 'versioning-test@test.com',
                'application_form_updated_by' => 'Test User',
                'application_form_updated_on' => '2023-04-06 15:44:41',
                'notifications' => $notificationIds,
                'users' => $userIds,
            ],
            $this->header,
        );
        $response->assertStatus(Config::get('statuscodes.STATUS_CREATED.code'));
        return $response->decodeResponseJson()['data'];
    }

    private function createUser(): int
    {
        $response = $this->json(
            'POST',
            self::TEST_URL_USER,
            [
                'firstname' => 'Version',
                'lastname' => 'Tester',
                'email' => 'version.tester.' . fake()->numerify('######') . '@test.com',
                'password' => 'Passw@rd1!',
                'sector_id' => 1,
                'organisation' => 'Test Organisation',
                'bio' => 'Test Biography',
                'domain' => 'https://testdomain.com',
                'link' => 'https://testlink.com/link',
                'orcid' => 'https://orcid.org/75697342',
                'contact_feedback' => 1,
                'contact_news' => 1,
            ],
            $this->header,
        );
        $response->assertStatus(Config::get('statuscodes.STATUS_CREATED.code'));
        return $response->decodeResponseJson()['data'];
    }
}
