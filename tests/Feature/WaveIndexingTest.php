<?php

namespace Tests\Feature;

use App\Models\Dataset;
use App\Models\DatasetVersion;
use App\Models\DatasetVersionHasDatasetVersion;
use App\Models\Team;
use App\Services\Gwdm\Gwdm2xHandler;
use App\Services\Search\WaveIndex;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tests\Traits\MockExternalApis;

class WaveIndexingTest extends TestCase
{
    use MockExternalApis {
        setUp as commonSetUp;
    }

    protected function setUp(): void
    {
        $this->commonSetUp();
        $this->disableObservers();
    }

    public function test_indexes_the_study_pids_the_stored_metadata_names(): void
    {
        $studyPid = (string) Str::uuid();
        $this->version(['summary' => ['title' => 'Northshore Life Course Study']], $studyPid);
        $wave = $this->version($this->waveMetadata([['pid' => $studyPid]]));

        $document = $wave->fresh()->toSearchableArray();
        $this->assertSame([$studyPid], $document[WaveIndex::FIELD]);
        $this->assertTrue($document[WaveIndex::IS_WAVE]);
    }

    public function test_a_wave_of_entry_without_a_pid_is_not_indexed_even_once_linkage_extraction_resolved_it(): void
    {
        $study = $this->version(['summary' => ['title' => 'Northshore Life Course Study']]);
        $wave = $this->version($this->waveMetadata([['url' => 'https://example.org/en/dataset/' . $study->dataset_id]]));
        DatasetVersionHasDatasetVersion::create([
            'dataset_version_source_id' => $wave->id,
            'dataset_version_target_id' => $study->id,
            'linkage_type' => 'waveOf',
            'direct_linkage' => 1,
            'description' => Gwdm2xHandler::LINKAGE_DESCRIPTION,
        ]);

        $this->assertSame([], $wave->fresh()->toSearchableArray()[WaveIndex::FIELD]);
    }

    private function waveMetadata(array $waveOf): array
    {
        return [
            'summary' => ['title' => 'Wave 1'],
            'linkage' => ['datasetLinkage' => ['waveOf' => $waveOf]],
        ];
    }

    private function version(array $gwdm, ?string $pid = null): DatasetVersion
    {
        $dataset = Dataset::factory()->for(Team::factory()->create())->create([
            'pid' => $pid ?? (string) Str::uuid(),
            'status' => Dataset::STATUS_ACTIVE,
            'partner_context' => 'PRUK',
        ]);

        return DatasetVersion::create([
            'dataset_id' => $dataset->id,
            'version' => 1,
            'patch' => null,
            'metadata' => ['gwdmVersion' => '2.3', 'metadata' => $gwdm],
            'gwdm_version' => '2.3',
            'title' => $gwdm['summary']['title'],
            'short_title' => $gwdm['summary']['title'],
        ]);
    }
}
