<?php

namespace Tests\Unit\Services\Search;

use App\Models\DatasetVersion;
use App\Services\DatasetService;
use App\Services\Search\MetadataSummaryIndex;
use App\Services\TypesenseService;
use Mockery;
use Mockery\MockInterface;
use ReflectionMethod;
use Tests\TestCase;

class MetadataSummaryIndexTest extends TestCase
{
    private MockInterface $typesense;

    private MockInterface $writer;

    private MetadataSummaryIndex $index;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'typesense.summary_embedding_config.import_batch_size' => 2,
            'typesense.summary_embedding_config.import_timeout' => 30,
        ]);

        $this->writer = Mockery::mock(TypesenseService::class);
        $this->typesense = Mockery::mock(TypesenseService::class);
        $this->typesense->shouldReceive('withTimeout')->with(30)->andReturn($this->writer);
        // Writes must go through the timed client, never the default one.
        $this->typesense->shouldNotReceive('importDocuments', 'deleteDocumentsWhere');

        $this->index = new MetadataSummaryIndex($this->typesense);
    }

    private function invokePrivate(string $method, ...$args): mixed
    {
        return (new ReflectionMethod(MetadataSummaryIndex::class, $method))->invoke($this->index, ...$args);
    }

    /** A searchable version with some descriptive metadata. */
    private function version(
        array $summary = ['abstract' => 'Some abstract', 'description' => 'Some description'],
        ?string $title = 'Study',
        int $datasetId = 7,
        array $otherMetadata = [],
        bool $searchable = true,
    ): DatasetVersion {
        $envelope = [
            'metadata' => ['summary' => $summary] + $otherMetadata
            ];

        $service = Mockery::mock(DatasetService::class);
        $service->shouldReceive('getReconstructedMetadataEnvelope')->andReturn($envelope);
        $this->app->instance(DatasetService::class, $service);

        $version = Mockery::mock(DatasetVersion::class)->makePartial();
        $version->dataset_id = $datasetId;
        $version->version = 1;
        $version->title = $title;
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

    public function test_a_dataset_without_descriptive_metadata_is_skipped(): void
    {
        $version = $this->version();
        $version->title = '';
        $this->app->instance(DatasetService::class, tap(Mockery::mock(DatasetService::class), fn ($s) => $s
            ->shouldReceive('getReconstructedMetadataEnvelope')->andReturn(['metadata' => []])));

        [$count, $events] = $this->rebuildDataset($version);

        $this->assertSame(0, $count);
        $this->assertSame([['skipped', ['dataset_id' => 7, 'reason' => 'no summary metadata']]], $events);
    }

    public function test_every_summary_field_becomes_a_document(): void
    {
        $documents = collect($this->index->documentsFor($this->version(
            summary: [
                'abstract' => 'Some abstract',
                'description' => 'Some description',
                'keywords' => 'adhd;,;autism',
                'datasetAliases' => ['EBC'],
            ],
        )))->keyBy('id');

        $this->assertSame(
            ['7-title',  '7-keywords', '7-aliases', '7-abstract', '7-description'],
            $documents->keys()->all(),
        );
        $this->assertSame('keywords', $documents['7-keywords']['field']);
        $this->assertSame('adhd, autism', $documents['7-keywords']['text']);
        $this->assertSame('EBC', $documents['7-aliases']['text']);
    }

    public function test_empty_fields_are_left_out(): void
    {
        $documents = collect($this->index->documentsFor($this->version(['abstract' => 'An abstract.', 'description' => '   '])))->keyBy('id');
        $this->assertSame(['7-title', '7-abstract'], $documents->keys()->all());
    }

    public function test_keywords_are_trimmed_and_repeats_ignoring_case_are_dropped(): void
    {
        $documents = collect($this->index->documentsFor($this->version(['keywords' => 'Asthma;,; asthma ;,;COPD;,;'])))->keyBy('id');
        $this->assertSame('Asthma, COPD', $documents['7-keywords']['text']);
    }

    public function test_email_addresses_are_removed(): void
    {
        $documents = collect($this->index->documentsFor($this->version([
            'abstract' => 'For access email testing@example.com or the team.',
        ])))->keyBy('id');

        $this->assertSame('For access email [email removed] or the team.', $documents['7-abstract']['text']);
    }

    public function test_html_and_markdown_are_stripped(): void
    {
        $documents = collect($this->index->documentsFor($this->version(['abstract' => '<p>**Asthma** &amp; eczema</p>'])))->keyBy('id');
        $this->assertSame('Asthma & eczema', $documents['7-abstract']['text']);
    }

    public function test_every_document_carries_the_dataset_context(): void
    {
        $documents = collect($this->index->documentsFor($this->version([
            'abstract' => 'An abstract.',
            'publisher' => ['name' => 'Health Data Centre', 'gatewayId' => 'uk.health.example'],
            'datasetType' => 'Health and disease;,;Imaging',
            'populationSize' => 4200,
            'inPipeline' => 'Available',
        ])))->keyBy('id');

        foreach ($documents as $doc) {
            $this->assertSame('7', $doc['dataset_id']);
            $this->assertSame('Study', $doc['datasetTitle']);
            $this->assertSame('Health Data Centre', $doc['publisherName']);
            $this->assertSame('uk.health.example', $doc['publisherGatewayId']);
            $this->assertSame(['Health and disease', 'Imaging'], $doc['datasetType']);
            $this->assertSame(4200, $doc['populationSize']);
            $this->assertSame('Available', $doc['inPipeline']);
            $this->assertSame('HDRUK', $doc['partnerContext']);
        }
    }

    public function test_every_document_carries_the_structural_lists(): void
    {
        $documents = $this->index->documentsFor($this->version(
            summary: ['abstract' => 'An abstract.', 'keywords' => 'asthma'],
            otherMetadata: ['structuralMetadata' => [[
                'name' => 'maternity_episodes',
                'columns' => [
                    ['name' => 'TOWNSEND_2011_QUINTILE', 'description' => 'Townsend deprivation quintile'],
                    ['name' => 'birth_weight', 'description' => ''],
                ],
            ]]],
        ));

        $this->assertCount(3, $documents); // title, keywords, abstract
        foreach ($documents as $doc) {
            $this->assertSame(['maternity_episodes'], $doc['structuralTableNames']);
            $this->assertSame(['TOWNSEND_2011_QUINTILE', 'birth_weight'], $doc['structuralColumnNames']);
            $this->assertSame(['Townsend deprivation quintile'], $doc['structuralColumnDescriptions']);
        }
    }

    public function test_structural_metadata_never_becomes_its_own_document(): void
    {
        // Words only: the lists ride on the summary documents, and no
        // "columns" document is embedded.
        $documents = collect($this->index->documentsFor($this->version(
            summary: ['abstract' => 'An abstract.'],
            otherMetadata: ['structuralMetadata' => [['name' => 't', 'columns' => [['name' => 'c']]]]],
        )));

        $this->assertSame(['title', 'abstract'], $documents->pluck('field')->all());
    }

    public function test_the_structural_lists_are_searchable_but_not_embedded(): void
    {
        $fields = collect($this->index->schema()['fields'])->keyBy('name');

        foreach (['structuralTableNames', 'structuralColumnNames', 'structuralColumnDescriptions'] as $name) {
            $this->assertSame('string[]', $fields[$name]['type']);
            $this->assertTrue($fields[$name]['optional']);
        }
        $this->assertSame(['text'], $fields['embedding']['embed']['from']);
    }
}
