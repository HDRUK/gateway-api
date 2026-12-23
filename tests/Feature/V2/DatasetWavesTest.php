<?php

namespace Tests\Feature\V2;

use App\Models\Dataset;
use App\Models\DatasetVersion;
use App\Models\DatasetVersionHasDatasetVersion;
use App\Models\Team;
use App\Services\Gwdm\Gwdm2xHandler;
use App\Services\TypesenseService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Pennant\Feature;
use Tests\Fakes\FakeTypesenseService;
use Tests\TestCase;
use Tests\Traits\MockExternalApis;

class DatasetWavesTest extends TestCase
{
    use MockExternalApis {
        setUp as commonSetUp;
    }

    private const PRUK = ['x-partner-context' => 'PRUK'];

    private const HDRUK = ['x-partner-context' => 'HDRUK'];

    /** @var array<int, array<string, mixed>> */
    private array $documents = [];

    protected function setUp(): void
    {
        $this->commonSetUp();
        $this->disableObservers();
    }

    public function test_returns_not_found_for_a_dataset_that_does_not_exist(): void
    {
        $this->index();

        $this->json('GET', $this->url(999999), [], self::PRUK)->assertStatus(404);
    }

    public function test_returns_not_found_for_a_study_the_caller_cannot_read(): void
    {
        $study = $this->makeStudy('Northshore Life Course Study');
        $this->makeWave('Wave 1', [$study->pid], waveNumber: 1);
        $this->index();

        $this->json('GET', $this->url($study->id), [], self::HDRUK)->assertStatus(404);
    }

    public function test_returns_an_empty_list_for_a_dataset_that_has_no_waves(): void
    {
        $dataset = $this->makeStudy('Asthma registry', partnerContext: 'HDRUK');
        $this->index();

        $this->json('GET', $this->url($dataset->id), [], self::HDRUK)
            ->assertStatus(200)
            ->assertExactJson(['message' => 'success', 'data' => []]);
    }

    public function test_leaves_out_waves_that_are_no_longer_active_even_while_still_indexed(): void
    {
        $study = $this->makeStudy('Northshore Life Course Study');
        $this->makeWave('Wave 1', [$study->pid], waveNumber: 1);
        $retracted = $this->makeWave('Wave 2', [$study->pid], waveNumber: 2);
        $this->index();
        $retracted->update(['status' => Dataset::STATUS_ARCHIVED]);

        $response = $this->json('GET', $this->url($study->id), [], self::PRUK);

        $response->assertStatus(200);
        $this->assertSame(['Wave 1'], $this->titles($response->json('data')));
    }

    public function test_leaves_out_a_wave_that_no_longer_names_the_study_even_while_still_indexed(): void
    {
        $study = $this->makeStudy('Northshore Life Course Study');
        $this->makeWave('Wave 1', [$study->pid], waveNumber: 1);
        $moved = $this->makeWave('Wave 2', [$study->pid], waveNumber: 2);
        $this->index();
        $version = $moved->versions()->first();
        $metadata = $version->metadata;
        data_set($metadata, 'metadata.linkage.datasetLinkage.waveOf', [['pid' => (string) Str::uuid()]]);
        $version->update(['metadata' => $metadata]);

        $response = $this->json('GET', $this->url($study->id), [], self::PRUK);

        $response->assertStatus(200);
        $this->assertSame(['Wave 1'], $this->titles($response->json('data')));
    }

    public function test_leaves_out_waves_from_a_partner_context_the_caller_cannot_read(): void
    {
        Feature::activate('RenderSchemaPRUK');
        $study = $this->makeStudy('Northshore Life Course Study');
        $this->makeWave('Wave 1', [$study->pid], waveNumber: 1);
        $unreadable = $this->makeWave('Wave 2', [$study->pid], waveNumber: 2);
        $unreadable->update(['partner_context' => 'CRUK']);
        $this->index();

        $response = $this->json('GET', $this->url($study->id), [], self::HDRUK);

        $response->assertStatus(200);
        $this->assertSame(['Wave 1'], $this->titles($response->json('data')));
    }

    public function test_lists_a_wave_by_its_stored_metadata_whatever_linkage_extraction_has_written(): void
    {
        $study = $this->makeStudy('Northshore Life Course Study');
        $relatedDataset = $this->makeStudy('Northshore Biobank');
        $wave = $this->makeWave('Wave 1', [$study->pid], waveNumber: 1);
        DatasetVersionHasDatasetVersion::create([
            'dataset_version_source_id' => $wave->versions()->first()->id,
            'dataset_version_target_id' => $relatedDataset->versions()->first()->id,
            'linkage_type' => 'linkedDatasets',
            'direct_linkage' => 1,
            'description' => Gwdm2xHandler::LINKAGE_DESCRIPTION,
        ]);
        $this->index();

        $response = $this->json('GET', $this->url($study->id), [], self::PRUK);

        $response->assertStatus(200);
        $this->assertSame(['Wave 1'], $this->titles($response->json('data')));
    }

    public function test_the_number_of_queries_does_not_grow_with_the_number_of_waves(): void
    {
        $smallStudy = $this->makeStudy('Northshore Life Course Study');
        $largeStudy = $this->makeStudy('Southshore Cohort');
        foreach (range(1, 2) as $number) {
            $this->makeWave("Northshore wave {$number}", [$smallStudy->pid], waveNumber: $number);
        }
        foreach (range(1, 8) as $number) {
            $this->makeWave("Southshore wave {$number}", [$largeStudy->pid], waveNumber: $number);
        }
        $this->index();

        $queriesForTwo = $this->countQueries($this->url($smallStudy->id), 2);
        $queriesForEight = $this->countQueries($this->url($largeStudy->id), 8);

        $this->assertSame($queriesForTwo, $queriesForEight);
    }

    public function test_lists_the_waves_of_a_study_and_not_those_of_other_studies(): void
    {
        $study = $this->makeStudy('Northshore Life Course Study');
        $otherStudy = $this->makeStudy('Southshore Cohort');
        $wave = $this->makeWave('Wave 1', [$study->pid], waveNumber: 1, startDate: '2000-03-01', endDate: '2003-06-30');
        $this->makeWave('Southshore wave 1', [$otherStudy->pid], waveNumber: 1);
        $this->index();

        $response = $this->json('GET', $this->url($study->id), [], self::PRUK);

        $response->assertStatus(200);
        $response->assertExactJson([
            'message' => 'success',
            'data' => [[
                'id' => $wave->id,
                'pid' => $wave->pid,
                'title' => 'Wave 1',
                'wave' => ['id' => 'wave-1', 'type' => 'Contact wave', 'number' => 1, 'label' => 'Wave 1'],
                'start_date' => '2000-03-01',
                'end_date' => '2003-06-30',
            ]],
        ]);
    }

    public function test_lists_a_partners_waves_on_the_gateway_once_its_flag_is_on(): void
    {
        Feature::activate('RenderSchemaPRUK');
        $study = $this->makeStudy('Northshore Life Course Study');
        $this->makeWave('Wave 1', [$study->pid], waveNumber: 1);
        $this->index();

        $response = $this->json('GET', $this->url($study->id), [], self::HDRUK);

        $response->assertStatus(200);
        $this->assertSame(['Wave 1'], $this->titles($response->json('data')));
    }

    public function test_lists_every_wave_when_there_are_more_than_one_page_of_search_results(): void
    {
        $study = $this->makeStudy('Northshore Life Course Study');
        foreach (range(1, 251) as $number) {
            $this->makeWave("Wave {$number}", [$study->pid], waveNumber: $number);
        }
        $this->index();

        $response = $this->json('GET', $this->url($study->id), [], self::PRUK);

        $response->assertStatus(200);
        $this->assertCount(251, $response->json('data'));
    }

    public function test_orders_numbered_waves_first_then_by_start_date_then_by_pid(): void
    {
        $study = $this->makeStudy('Northshore Life Course Study');
        $this->makeWave('Genotyping sub-study', [$study->pid], startDate: '2001-01-01', pid: 'b-sub-study');
        $this->makeWave('Wave 2', [$study->pid], waveNumber: 2, startDate: '2005-01-01');
        $this->makeWave('Imaging sub-study', [$study->pid], startDate: '2001-01-01', pid: 'a-sub-study');
        $this->makeWave('Early sub-study', [$study->pid], startDate: '1999-01-01');
        $this->makeWave('Wave 1', [$study->pid], waveNumber: 1, startDate: '2000-01-01');
        $this->index();

        $response = $this->json('GET', $this->url($study->id), [], self::PRUK);

        $response->assertStatus(200);
        $this->assertSame(
            ['Wave 1', 'Wave 2', 'Early sub-study', 'Imaging sub-study', 'Genotyping sub-study'],
            $this->titles($response->json('data'))
        );
    }

    private function url(int $datasetId): string
    {
        return "/api/v2/datasets/{$datasetId}/waves";
    }

    private function makeStudy(string $title, string $partnerContext = 'PRUK'): Dataset
    {
        $metadata = $this->prukMetadata($title);
        data_set($metadata, 'linkage.datasetLinkage.waveOf', null);
        data_forget($metadata, 'population.wave');

        return $this->makeDataset($metadata, $partnerContext, (string) Str::uuid(), Dataset::STATUS_ACTIVE);
    }

    /**
     * @param  string[]  $studyPids
     */
    private function makeWave(
        string $title,
        array $studyPids,
        ?int $waveNumber = null,
        ?string $startDate = null,
        ?string $endDate = null,
        ?string $pid = null,
    ): Dataset {
        $metadata = $this->prukMetadata($title);
        data_set($metadata, 'linkage.datasetLinkage.waveOf', array_map(fn (string $p) => ['pid' => $p], $studyPids));
        data_set($metadata, 'population.wave', array_filter([
            'waveId' => Str::slug($title),
            'waveType' => $waveNumber === null ? 'Sub-study' : 'Contact wave',
            'waveNumber' => $waveNumber,
            'label' => $title,
        ], fn ($value) => $value !== null));
        data_set($metadata, 'provenance.temporal.startDate', $startDate);
        data_set($metadata, 'provenance.temporal.endDate', $endDate);

        return $this->makeDataset($metadata, 'PRUK', $pid ?? (string) Str::uuid(), Dataset::STATUS_ACTIVE);
    }

    private function makeDataset(array $metadata, string $partnerContext, string $pid, string $status): Dataset
    {
        $dataset = Dataset::factory()->for(Team::factory()->create())->create([
            'pid' => $pid,
            'status' => $status,
            'partner_context' => $partnerContext,
        ]);

        $version = DatasetVersion::create([
            'dataset_id' => $dataset->id,
            'version' => 1,
            'metadata' => ['gwdmVersion' => '2.3', 'metadata' => $metadata],
            'gwdm_version' => '2.3',
            'title' => $metadata['summary']['title'],
            'short_title' => $metadata['summary']['title'],
        ]);

        $this->documents[] = $version->fresh()->toSearchableArray();

        return $dataset;
    }

    private function prukMetadata(string $title): array
    {
        $sample = json_decode(
            file_get_contents(base_path('tests/Unit/test_files/pruk_dummy_data/dataset_01.json')),
            true
        );
        $metadata = $sample['metadata'];
        $metadata['summary']['title'] = $title;

        return $metadata;
    }

    private function index(): void
    {
        $this->app->instance(
            TypesenseService::class,
            (new FakeTypesenseService())->withDocuments((new DatasetVersion())->searchableAs(), $this->documents)
        );
    }

    private function countQueries(string $url, int $expectedWaves): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->json('GET', $url, [], self::PRUK)->assertStatus(200)->assertJsonCount($expectedWaves, 'data');
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }

    /** @return string[] */
    private function titles(array $data): array
    {
        return array_column($data, 'title');
    }
}
