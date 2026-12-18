<?php

namespace Tests\Unit\Services\Search\SearchTraits;

use App\Context\PartnerContext;
use App\Enums\SearchMatch;
use App\Models\DatasetVersion;
use App\Services\TypesenseService;
use Laravel\Pennant\Feature;
use Mockery;
use Tests\Fakes\FakeEmbeddedIndex;
use Tests\Fakes\FakeEmbeddedSearch;
use Tests\TestCase;

/**
 * SearchesEmbeddedDocuments, tested once through FakeEmbeddedSearch: ranking,
 * sifting, comparison mode, partner scoping and the query sent to Typesense.
 * Each real search's own tests cover only its matchFields() and queryBy().
 */
class SearchesEmbeddedDocumentsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Pin the limits, so a config change doesn't silently change what these tests prove.
        config(['typesense.fake_index' => [
            'distance_threshold' => 0.70,
            'per_dataset' => 5,
            'max_datasets' => 50,
        ]]);
    }

    /**
     * One Typesense hit: a document of a dataset. A null distance is a word
     * match that Typesense returned without a vector distance.
     */
    private function hit(int $datasetId, string $name, ?float $distance, int $tokensMatched = 0): array
    {
        return [
            'document' => [
                'id' => "{$datasetId}-{$name}",
                'dataset_id' => (string) $datasetId,
                'datasetTitle' => "Study {$datasetId}",
                'publisherName' => 'Example Custodian',
                'partnerContext' => 'HDRUK',
                'name' => $name,
                'text' => "Some {$name} text.",
            ],
            'text_match_info' => ['tokens_matched' => $tokensMatched],
        ] + ($distance !== null ? ['vector_distance' => $distance] : []);
    }

    private function group(int $datasetId, array $hits): array
    {
        return ['group_key' => [(string) $datasetId], 'hits' => $hits];
    }

    /**
     * The search with a fake Typesense. $searches receives the queries it
     * sent, so a test can check them.
     */
    private function service(array $results, ?array &$searches = null, array $datasetHits = [], string $partner = 'PRUK'): FakeEmbeddedSearch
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

        return new FakeEmbeddedSearch($typesense, $partnerContext);
    }

    // --- Ranking and sifting ---------------------------------------------

    public function test_match_all_keeps_only_datasets_matching_every_term_best_first(): void
    {
        $service = $this->service([
            ['grouped_hits' => [
                $this->group(1, [$this->hit(1, 'first', 0.6)]),
                $this->group(2, [$this->hit(2, 'second', 0.4)]),
                $this->group(3, [$this->hit(3, 'third', 0.5)]),
            ]],
            ['grouped_hits' => [
                $this->group(2, [$this->hit(2, 'fourth', 0.2)]),
                $this->group(1, [$this->hit(1, 'fifth', 0.3)]),
            ]],
        ]);

        $result = $service->search(['childhood asthma', 'air pollution']);

        // 3 matches only the first term; 2 (0.6 in total) is closer than 1 (0.9).
        $this->assertSame([2, 1], array_column($result['datasets'], 'id'));
        $this->assertSame('all', $result['match']);
        $this->assertSame('first', $result['datasets'][1]['matches'][0][0]['name']);
        $this->assertSame('fifth', $result['datasets'][1]['matches'][1][0]['name']);
    }

    public function test_match_any_ranks_datasets_matching_more_terms_first(): void
    {
        $service = $this->service([
            ['grouped_hits' => [
                $this->group(3, [$this->hit(3, 'third', 0.1)]),
                $this->group(1, [$this->hit(1, 'first', 0.6)]),
            ]],
            ['grouped_hits' => [
                $this->group(1, [$this->hit(1, 'second', 0.6)]),
            ]],
        ]);

        $result = $service->search(['childhood asthma', 'air pollution'], SearchMatch::ANY);

        $this->assertSame([1, 3], array_column($result['datasets'], 'id'));
        $this->assertSame('any', $result['match']);
        $this->assertSame([], $result['datasets'][1]['matches'][1]);
    }

    public function test_word_matches_come_before_meaning_matches(): void
    {
        $service = $this->service([
            ['grouped_hits' => [$this->group(1, [
                $this->hit(1, 'by_meaning', 0.3),
                $this->hit(1, 'by_words', 0.5, tokensMatched: 2),
            ])]],
        ]);

        $matches = $service->search(['childhood asthma'])['datasets'][0]['matches'][0];

        $this->assertSame(['by_words', 'by_meaning'], array_column($matches, 'name'));
        $this->assertSame(['words', 'meaning'], array_column($matches, 'matchedBy'));
    }

    public function test_hits_sharing_only_some_words_need_to_be_close_in_meaning(): void
    {
        $service = $this->service([
            ['grouped_hits' => [$this->group(1, [
                $this->hit(1, 'far', 0.9, tokensMatched: 1),
                $this->hit(1, 'close', 0.5, tokensMatched: 1),
            ])]],
        ]);

        $matches = $service->search(['childhood asthma'])['datasets'][0]['matches'][0];

        $this->assertSame(['close'], array_column($matches, 'name'));
        $this->assertSame('meaning', $matches[0]['matchedBy']);
    }

    public function test_a_match_carries_the_dataset_details_and_the_index_fields(): void
    {
        $service = $this->service([
            ['grouped_hits' => [$this->group(7, [
                $this->hit(7, 'asthma_status', 0.31234, tokensMatched: 1),
            ])]],
        ]);

        $dataset = $service->search(['asthma'])['datasets'][0];

        $this->assertSame('Study 7', $dataset['title']);
        $this->assertSame('Example Custodian', $dataset['publisherName']);
        // The id, then the index's own matchFields(), then how it matched.
        $this->assertSame([[
            'id' => '7-asthma_status',
            'name' => 'asthma_status',
            'matchedBy' => 'words',
            'distance' => 0.312,
        ]], $dataset['matches'][0]);
    }

    public function test_results_are_capped_at_max_datasets(): void
    {
        config(['typesense.fake_index.max_datasets' => 2]);
        $service = $this->service([
            ['grouped_hits' => [
                $this->group(1, [$this->hit(1, 'first', 0.1)]),
                $this->group(2, [$this->hit(2, 'second', 0.2)]),
                $this->group(3, [$this->hit(3, 'third', 0.3)]),
            ]],
        ]);

        $result = $service->search(['asthma']);

        $this->assertSame([1, 2], array_column($result['datasets'], 'id'));
    }

    // --- The query sent to Typesense --------------------------------------

    public function test_each_term_queries_the_index_by_text_and_meaning(): void
    {
        $searches = null;
        $service = $this->service([['grouped_hits' => []], ['grouped_hits' => []]], $searches);

        $service->search(['childhood asthma', 'air pollution']);

        $this->assertCount(2, $searches);
        $this->assertSame(['childhood asthma', 'air pollution'], array_column($searches, 'q'));
        $this->assertSame(FakeEmbeddedIndex::collectionName(), $searches[0]['collection']);
        $this->assertSame('text,embedding', $searches[0]['query_by']);
        $this->assertSame('embedding', $searches[0]['exclude_fields']);
        $this->assertStringContainsString('distance_threshold: 0.7', $searches[0]['vector_query']);
        $this->assertSame('dataset_id', $searches[0]['group_by']);
        $this->assertSame(5, $searches[0]['group_limit']);
        $this->assertSame(1, $searches[0]['num_typos']);
        $this->assertStringContainsString('k: 2000,', $searches[0]['vector_query']);
        $this->assertSame(250, $searches[0]['per_page']);
        $this->assertFalse($searches[0]['prefix']);
    }

    public function test_search_tuning_comes_from_config(): void
    {
        config([
            'typesense.fake_index.num_typos' => 2,
            'typesense.fake_index.vector_candidates' => 500,
            'typesense.fake_index.hits_per_term' => 100,
        ]);
        $searches = null;
        $service = $this->service([['grouped_hits' => []]], $searches);

        $service->search(['asthma']);

        $this->assertSame(2, $searches[0]['num_typos']);
        $this->assertStringContainsString('k: 500,', $searches[0]['vector_query']);
        $this->assertSame(100, $searches[0]['per_page']);
    }

    // --- Partner visibility -----------------------------------------------

    public function test_a_partner_caller_only_searches_its_own_partner(): void
    {
        $searches = null;
        $service = $this->service([['grouped_hits' => []]], $searches, partner: 'PRUK');

        $service->search(['asthma']);

        $this->assertSame('partnerContext:=[`PRUK`]', $searches[0]['filter_by']);
    }

    public function test_an_hdruk_caller_only_sees_partners_whose_flag_is_on(): void
    {
        Feature::flushCache();
        Feature::deactivate(array_values(PartnerContext::CROSS_CONTEXT_FLAGS));
        Feature::activate('RenderSchemaPRUK');
        $searches = null;
        $service = $this->service([['grouped_hits' => []]], $searches, partner: 'HDRUK');

        $service->search(['asthma']);

        $this->assertSame('partnerContext:=[`HDRUK`,`PRUK`]', $searches[0]['filter_by']);
    }

    public function test_an_hdruk_caller_with_no_flags_on_sees_only_hdruk(): void
    {
        Feature::flushCache();
        Feature::deactivate(array_values(PartnerContext::CROSS_CONTEXT_FLAGS));
        $searches = null;
        $service = $this->service([['grouped_hits' => []]], $searches, partner: 'HDRUK');

        $service->search(['asthma']);

        $this->assertSame('partnerContext:=[`HDRUK`]', $searches[0]['filter_by']);
    }

    // --- Comparison mode (dataset_ids) -------------------------------------

    public function test_dataset_ids_keep_their_order_and_fill_in_unmatched_datasets(): void
    {
        $searches = null;
        $service = $this->service(
            [['grouped_hits' => [$this->group(5, [$this->hit(5, 'fifth', 0.4)])]]],
            $searches,
            [['document' => ['dataset_id' => '9', 'title' => 'Study 9', 'publisherName' => 'Example Custodian']]],
        );

        $result = $service->search(['asthma'], SearchMatch::ALL, [9, 5, 404]);

        $this->assertStringContainsString('dataset_id:=[9,5,404]', $searches[0]['filter_by']);
        // 404 isn't readable by this caller (or isn't indexed), so it drops out.
        $this->assertSame([9, 5], array_column($result['datasets'], 'id'));
        $this->assertSame('Study 9', $result['datasets'][0]['title']);
        $this->assertSame([[]], $result['datasets'][0]['matches']);
    }

    public function test_dataset_ids_without_terms_return_just_the_datasets(): void
    {
        $typesense = Mockery::mock(TypesenseService::class);
        $typesense->shouldNotReceive('multiSearch');
        $typesense->shouldReceive('rawSearch')
            ->once()
            ->with((new DatasetVersion())->searchableAs(), '*', Mockery::on(
                fn (array $options) => $options['filter_by'] === 'partnerContext:=[`PRUK`] && dataset_id:=[7]'
            ))
            ->andReturn(['hits' => [
                ['document' => ['dataset_id' => '7', 'title' => 'Study 7', 'publisherName' => 'Example Custodian']],
            ]]);
        $partner = Mockery::mock(PartnerContext::class);
        $partner->shouldReceive('getPartner')->andReturn('PRUK');

        $result = (new FakeEmbeddedSearch($typesense, $partner))->search([], SearchMatch::ANY, [7]);

        $this->assertSame([['id' => 7, 'title' => 'Study 7', 'publisherName' => 'Example Custodian', 'matches' => []]], $result['datasets']);
    }

    // --- Narrowing another search (matchingDatasetIds) ---------------------

    public function test_matching_dataset_ids_keeps_only_datasets_matching_every_term(): void
    {
        $service = $this->service([
            ['grouped_hits' => [
                $this->group(1, [$this->hit(1, 'first', 0.6)]),
                $this->group(2, [$this->hit(2, 'second', 0.4)]),
                $this->group(3, [$this->hit(3, 'third', 0.5)]),
            ]],
            ['grouped_hits' => [
                $this->group(2, [$this->hit(2, 'fourth', 0.2)]),
                $this->group(1, [$this->hit(1, 'fifth', 0.3)]),
            ]],
        ]);

        $ids = $service->matchingDatasetIds(['pregnancy outcomes', 'depression measures']);

        $this->assertEqualsCanonicalizing([1, 2], $ids);
    }

    public function test_matching_dataset_ids_is_not_capped_at_the_response_dataset_limit(): void
    {
        // max_datasets caps the search response; as a search filter every
        // matching dataset must count, or results beyond it would vanish.
        config(['typesense.fake_index.max_datasets' => 1]);

        $service = $this->service([
            ['grouped_hits' => [
                $this->group(1, [$this->hit(1, 'bmi', 0.3)]),
                $this->group(2, [$this->hit(2, 'body_mass_index', 0.2)]),
            ]],
        ]);

        $this->assertEqualsCanonicalizing([1, 2], $service->matchingDatasetIds(['bmi']));
    }

    public function test_matching_dataset_ids_are_best_first(): void
    {
        // Regression: the main search sorts by this order, so exposing the
        // scores must not change it.
        $service = $this->service([
            ['grouped_hits' => [
                $this->group(1, [$this->hit(1, 'far', 0.5)]),
                $this->group(2, [$this->hit(2, 'words_only', null, tokensMatched: 1)]),
                $this->group(3, [$this->hit(3, 'close', 0.1)]),
            ]],
        ]);

        $this->assertSame([3, 1, 2], $service->matchingDatasetIds(['bmi']));
    }

    // --- Scores for each matching dataset (matchingDatasetScores) ----------

    public function test_a_dataset_scores_its_closest_document(): void
    {
        $service = $this->service([
            ['grouped_hits' => [
                $this->group(1, [$this->hit(1, 'far', 0.5), $this->hit(1, 'close', 0.2)]),
                $this->group(2, [$this->hit(2, 'middle', 0.3)]),
            ]],
        ]);

        $this->assertSame([
            1 => ['distance' => 0.2, 'containsWords' => false],
            2 => ['distance' => 0.3, 'containsWords' => false],
        ], $service->matchingDatasetScores(['bmi']));
    }

    public function test_a_word_match_without_a_distance_has_a_null_distance(): void
    {
        // Ranked as 1.0, but reported as "no distance", not as a far match.
        $service = $this->service([
            ['grouped_hits' => [$this->group(4, [$this->hit(4, 'bmi', null, tokensMatched: 1)])]],
        ]);

        $this->assertSame(
            [4 => ['distance' => null, 'containsWords' => true]],
            $service->matchingDatasetScores(['bmi']),
        );
    }

    public function test_a_distance_wins_over_a_word_match_without_one(): void
    {
        $service = $this->service([
            ['grouped_hits' => [$this->group(5, [
                $this->hit(5, 'description', null, tokensMatched: 1),
                $this->hit(5, 'keywords', 0.166),
            ])]],
        ]);

        $this->assertSame(
            [5 => ['distance' => 0.166, 'containsWords' => true]],
            $service->matchingDatasetScores(['smoking']),
        );
    }

    public function test_with_several_terms_the_weakest_term_decides(): void
    {
        // containsWords only when every term was found by its words.
        $service = $this->service([
            ['grouped_hits' => [$this->group(6, [$this->hit(6, 'first', 0.1, tokensMatched: 2)])]],
            ['grouped_hits' => [$this->group(6, [$this->hit(6, 'second', 0.4)])]],
        ]);

        $this->assertSame(
            [6 => ['distance' => 0.4, 'containsWords' => false]],
            $service->matchingDatasetScores(['pregnancy outcomes', 'depression']),
        );
    }

    public function test_matching_dataset_ids_are_scoped_to_the_partner(): void
    {
        $searches = null;
        $service = $this->service([['grouped_hits' => []]], $searches);

        $this->assertSame([], $service->matchingDatasetIds(['bmi']));
        $this->assertStringStartsWith('partnerContext:=', $searches[0]['filter_by']);
        $this->assertStringNotContainsString('dataset_id:=', $searches[0]['filter_by']);
    }
}
