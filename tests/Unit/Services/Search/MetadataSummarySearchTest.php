<?php

namespace Tests\Unit\Services\Search;

use App\Context\PartnerContext;
use App\Http\Requests\Search\MetadataSummarySearch as MetadataSummarySearchRequest;
use App\Services\Search\MetadataSummaryIndex;
use App\Services\Search\MetadataSummarySearch;
use App\Services\Search\VariableIndex;
use App\Services\TypesenseService;
use Illuminate\Support\Facades\Validator;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class MetadataSummarySearchTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Pin the limits, so a config change doesn't silently change what these tests prove.
        config([
            'typesense.summary_embedding_config.distance_threshold' => 0.70,
            'typesense.summary_embedding_config.per_dataset' => 5,
            'typesense.summary_embedding_config.max_datasets' => 50,
        ]);
    }

    /**
     * One Typesense hit: a summary field document of a dataset. A null
     * distance is a word match returned without a vector distance.
     */
    private function hit(int $datasetId, string $field, ?float $distance, int $tokensMatched = 0, string $text = ''): array
    {
        return [
            'document' => [
                'id' => "{$datasetId}-{$field}",
                'dataset_id' => (string) $datasetId,
                'datasetTitle' => "Study {$datasetId}",
                'publisherName' => 'Example Custodian',
                'partnerContext' => 'HDRUK',
                'field' => $field,
                'text' => $text !== '' ? $text : "Some {$field} text.",
            ],
            'text_match_info' => ['tokens_matched' => $tokensMatched],
        ] + ($distance !== null ? ['vector_distance' => $distance] : []);
    }

    private function group(int $datasetId, array $hits): array
    {
        return ['group_key' => [(string) $datasetId], 'hits' => $hits];
    }

    /**
     * The service with a fake Typesense. $searches receives the queries the
     * service sent, so a test can check them.
     */
    private function service(array $results, ?array &$searches = null, array $datasetHits = [], string $partner = 'HDRUK'): MetadataSummarySearch
    {
        $typesense = Mockery::mock(TypesenseService::class);
        $typesense->shouldReceive('multiSearch')
            ->once()
            ->andReturnUsing(function (array $sent) use ($results, &$searches) {
                $searches = $sent;

                return ['results' => $results];
            });
        $typesense->shouldReceive('rawSearch')->andReturn(['hits' => $datasetHits]);

        $partnerContext = Mockery::mock(PartnerContext::class);
        $partnerContext->shouldReceive('getPartner')->andReturn($partner);

        return new MetadataSummarySearch($typesense, $partnerContext);
    }

    public function test_a_match_carries_the_field_and_its_text(): void
    {
        $service = $this->service([
            ['grouped_hits' => [$this->group(7, [
                $this->hit(7, 'keywords', 0.31234, tokensMatched: 1, text: 'Asthma, COPD'),
            ])]],
        ]);

        $dataset = $service->search(['asthma'])['datasets'][0];

        $this->assertSame('Study 7', $dataset['title']);
        $this->assertSame('Example Custodian', $dataset['publisherName']);
        // matches[0] is the list for the first (and only) term.
        $this->assertSame([[
            'id' => '7-keywords',
            'field' => 'keywords',
            'text' => 'Asthma, COPD',
            'matchedBy' => 'words',
            'distance' => 0.312,
        ]], $dataset['matches'][0]);
    }

    // --- Similarity tier of each matched dataset --------------------------

    public function test_each_dataset_gets_a_tier_from_its_closest_document(): void
    {
        config(['typesense.summary_embedding_config.similarity_tiers' => ['strong' => 0.13, 'good' => 0.16]]);
        $service = $this->service([['grouped_hits' => [
            $this->group(1, [$this->hit(1, 'title', 0.25), $this->hit(1, 'keywords', 0.13)]),
            $this->group(2, [$this->hit(2, 'abstract', 0.16)]),
            $this->group(3, [$this->hit(3, 'description', 0.161)]),
        ]]]);

        // Each boundary belongs to the stronger tier; best first, as ranked.
        $this->assertSame([
            1 => ['tier' => 'strong', 'distance' => 0.13, 'containsWords' => false],
            2 => ['tier' => 'good', 'distance' => 0.16, 'containsWords' => false],
            3 => ['tier' => 'weak', 'distance' => 0.161, 'containsWords' => false],
        ], $service->matchingSimilarities(['maternal mental health']));
    }

    public function test_a_word_match_without_a_distance_is_an_exact_match(): void
    {
        $service = $this->service([['grouped_hits' => [
            $this->group(4, [$this->hit(4, 'description', null, tokensMatched: 3)]),
        ]]]);

        $this->assertSame(
            [4 => ['tier' => 'exact', 'distance' => null, 'containsWords' => true]],
            $service->matchingSimilarities(['maternal mental health']),
        );
    }

    public function test_a_word_match_with_a_distance_keeps_its_tier(): void
    {
        // Containing the words is reported separately, not as a tier.
        config(['typesense.summary_embedding_config.similarity_tiers' => ['strong' => 0.13, 'good' => 0.16]]);
        $service = $this->service([['grouped_hits' => [
            $this->group(902, [$this->hit(902, 'title', 0.115, tokensMatched: 1)]),
        ]]]);

        $this->assertSame(
            [902 => ['tier' => 'strong', 'distance' => 0.115, 'containsWords' => true]],
            $service->matchingSimilarities(['autism']),
        );
    }

    // --- The query sent to Typesense --------------------------------------

    public function test_each_term_queries_the_summary_collection_by_text_and_meaning(): void
    {
        $searches = null;
        $service = $this->service([['grouped_hits' => []], ['grouped_hits' => []]], $searches);

        $service->search(['childhood asthma', 'air pollution']);

        $this->assertCount(2, $searches);
        $this->assertSame(['childhood asthma', 'air pollution'], array_column($searches, 'q'));
        $this->assertSame(MetadataSummaryIndex::collectionName(), $searches[0]['collection']);
        $this->assertSame(
            'text,publisherName,structuralTableNames,structuralColumnNames,structuralColumnDescriptions,embedding',
            $searches[0]['query_by'],
        );
    }

    public function test_hits_leave_out_the_embedding_and_the_structural_lists(): void
    {
        $searches = null;
        $service = $this->service([['grouped_hits' => []]], $searches);

        $service->search(['asthma']);

        $this->assertSame(
            'embedding,structuralTableNames,structuralColumnNames,structuralColumnDescriptions',
            $searches[0]['exclude_fields'],
        );
    }

    public function test_summary_search_allows_two_typos_by_default(): void
    {
        $searches = null;
        $service = $this->service([['grouped_hits' => []]], $searches);

        $service->search(['asthma']);

        $this->assertSame(2, $searches[0]['num_typos']);
    }

    public function test_each_index_has_its_own_collection(): void
    {
        config(['scout.prefix' => '']);

        $this->assertSame('dataset_variables', VariableIndex::collectionName());
        $this->assertSame('metadata_summary', MetadataSummaryIndex::collectionName());
    }

    // --- Request validation -----------------------------------------------

    #[DataProvider('requestCases')]
    public function test_request_validation(array $data, bool $passes): void
    {
        $validator = Validator::make($data, MetadataSummarySearchRequest::create('/', 'POST', $data)->rules());

        $this->assertSame($passes, ! $validator->fails());
    }

    public static function requestCases(): array
    {
        return [
            'two terms' => [['terms' => ['childhood asthma', 'air pollution']], true],
            'compare mode' => [['terms' => ['asthma'], 'match' => 'any', 'dataset_ids' => [1, 2]], true],
            'compare with no terms yet' => [['dataset_ids' => [1, 2]], true],
            'no terms' => [['terms' => []], false],
            'nothing at all' => [[], false],
            'too many terms' => [['terms' => ['a1', 'b2', 'c3', 'd4', 'e5', 'f6', 'g7']], false],
            'term too short' => [['terms' => ['a']], false],
            'term too long' => [['terms' => [str_repeat('a', 101)]], false],
            'duplicate terms' => [['terms' => ['COPD', 'copd']], false],
            'filter syntax' => [['terms' => ['copd`] || x:=[`']], false],
            'html' => [['terms' => ['<script>']], false],
            'unknown match' => [['terms' => ['asthma'], 'match' => 'most'], false],
            'bad dataset id' => [['terms' => ['asthma'], 'dataset_ids' => ['abc']], false],
            'zero dataset id' => [['terms' => ['asthma'], 'dataset_ids' => [0]], false],
            'too many dataset ids' => [['dataset_ids' => range(1, 51)], false],
        ];
    }
}
