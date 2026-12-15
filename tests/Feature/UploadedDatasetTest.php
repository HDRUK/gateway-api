<?php

namespace Tests\Feature;

use App\Models\Dataset;
use App\Models\DatasetVersion;
use App\Models\Team;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;
use Tests\Traits\Authorization;
use Tests\Traits\MockExternalApis;

class UploadedDatasetTest extends TestCase
{
    use Authorization;
    use MockExternalApis {
        setUp as commonSetUp;
    }

    private const UPLOADED_FILE = '/tests/Unit/test_files/gwdm_v2_uploaded.json';

    protected $header = [];

    public function setUp(): void
    {
        $this->commonSetUp();
    }

    public function test_an_uploaded_dataset_is_a_draft_of_the_uploading_team(): void
    {
        $team = $this->uploadingTeam();

        $upload = $this->uploadDataset($team);

        $dataset = Dataset::findOrFail($upload['entity_id']);
        $this->assertSame(Dataset::STATUS_DRAFT, $dataset->status);
        $this->assertSame($team->id, (int) $dataset->team_id);
        $this->assertSame($upload['uuid'], $dataset->pid);
        $this->assertSame((int) $upload['user_id'], (int) $dataset->user_id);
    }

    public function test_an_uploaded_dataset_stores_the_file_as_submitted(): void
    {
        $upload = $this->uploadDataset($this->uploadingTeam());

        $this->assertEquals($this->uploadedFile(), $this->storedVersion($upload)->metadata['original_metadata']);
    }

    public function test_an_uploaded_dataset_identifies_itself_and_keeps_the_file_s_version(): void
    {
        $upload = $this->uploadDataset($this->uploadingTeam());

        $required = $this->storedVersion($upload)->metadata['metadata']['required'];
        $this->assertSame((string) $upload['entity_id'], $required['gatewayId']);
        $this->assertSame($upload['uuid'], $required['gatewayPid']);
        $this->assertSame($this->uploadedFile()['required']['version'], $required['version']);
    }

    public function test_an_uploaded_dataset_records_the_schema_it_was_uploaded_as(): void
    {
        $upload = $this->uploadDataset($this->uploadingTeam());

        $version = $this->storedVersion($upload);
        $this->assertSame('GWDM', $version->source_schema_model);
        $this->assertSame('2.0', $version->source_schema_version);
    }

    public function test_an_uploaded_dataset_records_the_uploader_and_that_it_came_from_a_file_upload(): void
    {
        $upload = $this->uploadDataset($this->uploadingTeam());

        $version = $this->storedVersion($upload);
        $this->assertSame((int) $upload['user_id'], (int) $version->user_id);
        $this->assertSame('UPLOAD', $version->origin?->value);
    }

    private function uploadingTeam(): Team
    {
        return Team::whereNull('pid')->firstOrFail();
    }

    private function uploadDataset(Team $team): array
    {
        $response = $this->json(
            'POST',
            '/api/v1/files?entity_flag=dataset-from-upload&input_schema=GWDM&input_version=2.0&team_id=' . $team->id,
            ['file' => new UploadedFile(getcwd() . self::UPLOADED_FILE, 'gwdm_v2_uploaded.json')],
            [
                'Accept' => 'application/json',
                'Content-Type' => 'multipart/form-data',
                'Authorization' => $this->header['Authorization'],
            ]
        );

        $response->assertStatus(200);

        return $response->decodeResponseJson()['data'];
    }

    private function storedVersion(array $upload): DatasetVersion
    {
        return DatasetVersion::where('dataset_id', $upload['entity_id'])->sole();
    }

    private function uploadedFile(): array
    {
        return json_decode(file_get_contents(getcwd() . self::UPLOADED_FILE), true);
    }
}
