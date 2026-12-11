<?php

namespace Tests\Feature;

use App\Models\DatasetVersion;
use App\Services\TypesenseService;
use Database\Seeders\PrukCrocodSampleSeeder;
use Mockery;
use Mockery\MockInterface;
use Tests\Fakes\FakeEmbeddedIndex;
use Tests\TestCase;
use Tests\Traits\MockExternalApis;

/**
 * IndexesEmbeddedDocuments::rebuild() end to end, through FakeEmbeddedIndex
 * over the PRUK sample datasets: what a full rebuild and a resumed one do
 * to the collection before indexing each dataset.
 */
class EmbeddedIndexRebuildTest extends TestCase
{
    use MockExternalApis {
        setUp as commonSetUp;
    }

    private MockInterface $typesense;

    private MockInterface $writer;

    private array $imported = [];

    private array $events = [];

    protected function setUp(): void
    {
        $this->commonSetUp();
        $this->seed(PrukCrocodSampleSeeder::class);

        config(['typesense.fake_index' => [
            'partners' => 'PRUK',
            'import_batch_size' => 100,
            'import_timeout' => 30,
        ]]);

        $this->writer = Mockery::mock(TypesenseService::class);
        $this->writer->shouldReceive('importDocuments')->andReturnUsing(function (string $collection, array $batch) {
            array_push($this->imported, ...$batch);

            return array_fill(0, count($batch), ['success' => true]);
        });

        $this->typesense = Mockery::mock(TypesenseService::class);
        $this->typesense->shouldReceive('withTimeout')->andReturn($this->writer);
    }

    /** Two documents for every dataset, whatever its metadata. */
    private function index(bool $collectionExists): FakeEmbeddedIndex
    {
        $this->typesense->shouldReceive('collectionExists')->with(FakeEmbeddedIndex::collectionName())->andReturn($collectionExists);

        $index = new FakeEmbeddedIndex($this->typesense);
        $index->documents = [
            ['id' => 'a', 'dataset_id' => '0', 'datasetTitle' => 'Study'],
            ['id' => 'b', 'dataset_id' => '0', 'datasetTitle' => 'Study'],
        ];

        return $index;
    }

    private function rebuild(FakeEmbeddedIndex $index, bool $resume): int
    {
        return $index->rebuild(function (string $event, array $context) {
            $this->events[] = [$event, $context];
        }, $resume);
    }

    private function eventNames(): array
    {
        return array_column($this->events, 0);
    }

    /** @return int[] the PRUK datasets a rebuild indexes */
    private function searchableDatasetIds(): array
    {
        return DatasetVersion::query()->indexEligible()
            ->whereHas('dataset', fn ($q) => $q->where('partner_context', 'PRUK'))
            ->get()
            ->filter(fn (DatasetVersion $v) => $v->shouldBeSearchable())
            ->map(fn (DatasetVersion $v) => (int) $v->dataset_id)
            ->values()
            ->all();
    }

    // --- Full rebuild (resume: false) ---------------------------------------

    public function test_a_full_rebuild_drops_and_recreates_an_existing_collection(): void
    {
        $this->typesense->shouldReceive('dropCollection')->once()->with(FakeEmbeddedIndex::collectionName());
        $this->typesense->shouldReceive('createCollection')->once()->with(['name' => FakeEmbeddedIndex::collectionName(), 'fields' => []]);
        // A full rebuild starts empty, so it never asks what's already indexed.
        $this->writer->shouldNotReceive('rawSearch');

        $total = $this->rebuild($this->index(collectionExists: true), resume: false);

        $this->assertSame(['dropping', 'creating', 'started'], array_slice($this->eventNames(), 0, 3));
        $this->assertNotEmpty($this->searchableDatasetIds());
        $this->assertSame(count($this->searchableDatasetIds()) * 2, $total);
        $this->assertCount($total, $this->imported);
    }

    public function test_a_full_rebuild_creates_a_missing_collection_without_dropping(): void
    {
        $this->typesense->shouldNotReceive('dropCollection');
        $this->typesense->shouldReceive('createCollection')->once();
        $this->writer->shouldNotReceive('rawSearch');

        $this->rebuild($this->index(collectionExists: false), resume: false);

        $this->assertSame(['creating', 'started'], array_slice($this->eventNames(), 0, 2));
    }

    // --- Resumed rebuild (resume: true) -------------------------------------

    public function test_resume_without_a_collection_builds_one_from_scratch(): void
    {
        $this->typesense->shouldNotReceive('dropCollection');
        $this->typesense->shouldReceive('createCollection')->once();
        // Nothing to resume from: no pruning, no indexed counts.
        $this->writer->shouldNotReceive('rawSearch', 'deleteDocumentsWhere');

        $total = $this->rebuild($this->index(collectionExists: false), resume: true);

        $this->assertSame(['creating', 'started'], array_slice($this->eventNames(), 0, 2));
        $this->assertSame(count($this->searchableDatasetIds()) * 2, $total);
    }

    public function test_resume_keeps_the_collection_and_skips_datasets_already_indexed(): void
    {
        $this->typesense->shouldNotReceive('dropCollection', 'createCollection');
        $this->writer->shouldReceive('deleteDocumentsWhere')->once()
            ->with(FakeEmbeddedIndex::collectionName(), 'partnerContext:!=[`PRUK`]')
            ->andReturn(['num_deleted' => 0]);
        // An earlier run indexed both documents of every dataset.
        $this->writer->shouldReceive('rawSearch')->andReturn(['facet_counts' => [['counts' => array_map(
            fn (int $id) => ['value' => (string) $id, 'count' => 2],
            $this->searchableDatasetIds(),
        )]]]);

        $total = $this->rebuild($this->index(collectionExists: true), resume: true);

        $this->assertSame(0, $total);
        $this->assertSame([], $this->imported);
        $this->assertSame(['pruned', 'resuming', 'started'], array_slice($this->eventNames(), 0, 3));
        $this->assertContains(['resuming', ['indexed' => count($this->searchableDatasetIds())]], $this->events);
        $skipped = array_filter($this->events, fn ($e) => $e[0] === 'skipped' && $e[1]['reason'] === 'already indexed');
        $this->assertCount(count($this->searchableDatasetIds()), $skipped);
    }
}
