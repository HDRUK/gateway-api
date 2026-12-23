<?php

namespace Tests\Feature\V2;

use App\Models\Dataset;
use App\Models\DatasetVersion;
use App\Models\Team;
use App\Services\Search\WaveIndex;
use App\Services\TypesenseService;
use Illuminate\Support\Str;
use Tests\Fakes\FakeTypesenseService;
use Tests\TestCase;
use Tests\Traits\MockExternalApis;

class SearchStudiesAndWavesTest extends TestCase
{
    use MockExternalApis {
        setUp as commonSetUp;
    }

    private const URL = '/api/v2/search/aggregation';

    private const PRUK = ['x-partner-context' => 'PRUK'];

    /** @var array<int, array<string, mixed>> */
    private array $documents = [];

    protected function setUp(): void
    {
        $this->commonSetUp();
        $this->disableObservers();
    }

    public function test_a_search_without_the_wave_filter_returns_studies_and_waves(): void
    {
        $this->makeStudiesAndWaves();

        $this->assertEqualsCanonicalizing(
            ['Northshore Life Course Study', 'Legacy Cohort', 'Wave 1', 'Wave 2'],
            $this->titles($this->search()),
        );
    }

    public function test_studies_include_records_from_before_gwdm_2_3(): void
    {
        $this->makeStudiesAndWaves();

        $this->assertEqualsCanonicalizing(
            ['Northshore Life Course Study', 'Legacy Cohort'],
            $this->titles($this->search(['false'])),
        );
    }

    public function test_every_faceted_dataset_field_is_faceted_in_the_collection(): void
    {
        $schema = array_column((new DatasetVersion())->typesenseCollectionSchema()['fields'], null, 'name');

        foreach (explode(',', config('typesense.facet_map.datasets')) as $field) {
            $this->assertTrue($schema[$field]['facet'] ?? false, "{$field} is in facet_map but not faceted in the schema");
        }
    }

    public function test_counts_the_studies_and_waves_a_search_finds(): void
    {
        $this->makeStudiesAndWaves();

        $this->assertSame(['false' => 2, 'true' => 2], $this->waveCounts($this->search()));
    }

    public function test_filtering_to_waves_returns_only_waves_and_still_counts_both(): void
    {
        $this->makeStudiesAndWaves();

        $results = $this->search(['true']);

        $this->assertEqualsCanonicalizing(['Wave 1', 'Wave 2'], $this->titles($results));
        $this->assertSame(['false' => 2, 'true' => 2], $this->waveCounts($results));
    }

    private function makeStudiesAndWaves(): void
    {
        $study = $this->makeDataset('Northshore Life Course Study', '2.3', null);
        $this->makeDataset('Legacy Cohort', '2.0', [['pid' => $study->pid]]);
        $this->makeDataset('Wave 1', '2.3', [['pid' => $study->pid]]);
        $this->makeDataset('Wave 2', '2.3', [['url' => 'https://example.com/northshore']]);
        $this->app->instance(
            TypesenseService::class,
            (new FakeTypesenseService())->withDocuments((new DatasetVersion())->searchableAs(), $this->documents)
        );
    }

    private function makeDataset(string $title, string $gwdmVersion, ?array $waveOf): Dataset
    {
        $sample = json_decode(
            file_get_contents(base_path('tests/Unit/test_files/pruk_dummy_data/dataset_01.json')),
            true
        );
        $metadata = $sample['metadata'];
        $metadata['summary']['title'] = $title;
        data_set($metadata, 'linkage.datasetLinkage.waveOf', $waveOf);

        $dataset = Dataset::factory()->for(Team::factory()->create())->create([
            'pid' => (string) Str::uuid(),
            'status' => Dataset::STATUS_ACTIVE,
            'partner_context' => 'PRUK',
        ]);
        $version = DatasetVersion::create([
            'dataset_id' => $dataset->id,
            'version' => 1,
            'metadata' => ['gwdmVersion' => $gwdmVersion, 'metadata' => $metadata],
            'gwdm_version' => $gwdmVersion,
            'title' => $title,
            'short_title' => $title,
        ]);
        $this->documents[] = $version->fresh()->toSearchableArray();

        return $dataset;
    }

    /**
     * @param  string[]|null  $isWave
     * @return array<string, mixed>
     */
    private function search(?array $isWave = null): array
    {
        $body = ['query' => '', 'type' => 'datasets', 'providers' => ['HDRUK']];
        if ($isWave !== null) {
            $body['filters'] = ['dataset' => [WaveIndex::IS_WAVE => $isWave]];
        }

        $response = $this->json('POST', self::URL, $body, self::PRUK);
        $response->assertStatus(200);

        return $response->json('data.results.HDRUK');
    }

    /** @return string[] */
    private function titles(array $results): array
    {
        return array_map(fn (array $hit) => $hit['_source']['title'], $results['hits']);
    }

    /** @return array<string, int> */
    private function waveCounts(array $results): array
    {
        $counts = array_column($results['aggregations'][WaveIndex::IS_WAVE]['buckets'] ?? [], 'doc_count', 'key');
        ksort($counts);

        return $counts;
    }
}
