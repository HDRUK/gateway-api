<?php

namespace Tests\Unit\Services\Search;

use App\Models\DatasetVersion;
use App\Services\DatasetService;
use App\Services\Search\VariableIndex;
use App\Services\TypesenseService;
use Mockery;
use Mockery\MockInterface;
use ReflectionMethod;
use Tests\TestCase;

class VariableIndexTest extends TestCase
{
    private MockInterface $typesense;

    private MockInterface $writer;

    private VariableIndex $index;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'typesense.variables.import_batch_size' => 2,
            'typesense.variables.import_timeout' => 30,
        ]);

        $this->writer = Mockery::mock(TypesenseService::class);
        $this->typesense = Mockery::mock(TypesenseService::class);
        $this->typesense->shouldReceive('withTimeout')->with(30)->andReturn($this->writer);
        // Writes must go through the timed client, never the default one.
        $this->typesense->shouldNotReceive('importDocuments', 'deleteDocumentsWhere');

        $this->index = new VariableIndex($this->typesense);
    }

    private function invokePrivate(string $method, ...$args): mixed
    {
        return (new ReflectionMethod(VariableIndex::class, $method))->invoke($this->index, ...$args);
    }

    /** A searchable version whose metadata has $columns columns. */
    private function version(int $columns, int $datasetId = 7, bool $searchable = true): DatasetVersion
    {
        $envelope = ['metadata' => ['structuralMetadata' => [[
            'name' => 'Table',
            'columns' => array_map(fn (int $i) => ['name' => "column_{$i}"], range(0, $columns - 1)),
        ]]]];

        $service = Mockery::mock(DatasetService::class);
        $service->shouldReceive('getReconstructedMetadataEnvelope')->andReturn($envelope);
        $this->app->instance(DatasetService::class, $service);

        $version = Mockery::mock(DatasetVersion::class)->makePartial();
        $version->dataset_id = $datasetId;
        $version->version = 1;
        $version->title = 'Study';
        $version->setRelation('dataset', null);
        $version->shouldReceive('shouldBeSearchable')->andReturn($searchable);

        return $version;
    }

    private function rebuildDataset(DatasetVersion $version, array $alreadyIndexed = []): array
    {
        $events = [];
        $count = $this->invokePrivate('rebuildDataset', $version, function (string $event, array $context) use (&$events) {
            $events[] = [$event, $context];
        }, $alreadyIndexed);

        return [$count, $events];
    }

    public function test_a_dataset_without_variables_is_skipped(): void
    {
        $version = $this->version(1);
        $this->app->instance(DatasetService::class, tap(Mockery::mock(DatasetService::class), fn ($s) => $s
            ->shouldReceive('getReconstructedMetadataEnvelope')->andReturn(['metadata' => []])));

        [$count, $events] = $this->rebuildDataset($version);

        $this->assertSame(0, $count);
        $this->assertSame([['skipped', ['dataset_id' => 7, 'reason' => 'no variables']]], $events);
    }
}
