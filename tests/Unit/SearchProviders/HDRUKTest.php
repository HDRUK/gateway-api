<?php

namespace Tests\Unit\SearchProviders;

use Mockery;
use Tests\TestCase;
use App\Context\PartnerContext;
use App\Jobs\LogSearchAnalytics;
use App\Jobs\SearchAnalyticsData;
use App\SearchProviders\HDRUK;
use App\Models\DatasetVersion;
use App\Partners\PartnerExtensions;
use App\Models\Tool;
use App\Models\DataProviderColl;
use App\Services\Search\MetadataSummarySearch;
use App\Services\Search\VariableSearch;
use App\Services\TypesenseService;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Laravel\Pennant\Feature;

class HDRUKTest extends TestCase
{
    // -------------------------------------------------------------------------
    // collectionForFacetableFilter
    // -------------------------------------------------------------------------

    public function test_returns_collection_name_when_field_is_facet_enabled(): void
    {
        $provider = new HDRUK();

        $this->assertEquals(
            (new DatasetVersion())->searchableAs(),
            $provider->collectionForFacetableFilter('dataset', 'dataType')
        );
    }

    public function test_returns_null_when_field_exists_but_is_not_facet_enabled(): void
    {
        $provider = new HDRUK();

        // 'abstract' is a real DatasetVersion field but not marked facet:true.
        $this->assertNull($provider->collectionForFacetableFilter('dataset', 'abstract'));
    }

    public function test_returns_null_when_field_does_not_exist_on_the_model(): void
    {
        $provider = new HDRUK();

        // 'nonExistentField' has no matching schema entry on DatasetVersion.
        $this->assertNull($provider->collectionForFacetableFilter('dataset', 'nonExistentField'));
    }

    public function test_returns_collection_name_for_each_data_custodian_facet_field(): void
    {
        $provider = new HDRUK();
        $teamsCollection = (new \App\Models\Team())->searchableAs();

        foreach (['datasetTitles', 'dataType', 'geographicLocation'] as $field) {
            $this->assertEquals($teamsCollection, $provider->collectionForFacetableFilter('dataProvider', $field));
        }
    }

    public function test_returns_null_for_unknown_filter_type(): void
    {
        $provider = new HDRUK();

        $this->assertNull($provider->collectionForFacetableFilter('not_a_real_type', 'dataType'));
    }

    public function test_returns_collection_name_for_each_tool_facet_field(): void
    {
        $provider = new HDRUK();
        $toolsCollection = (new Tool())->searchableAs();

        foreach (['license', 'programmingLanguages', 'typeCategory'] as $field) {
            $this->assertEquals($toolsCollection, $provider->collectionForFacetableFilter('tool', $field));
        }
    }

    /**
     * Regression: FILTER_TYPE_MAP previously mapped the 'data_custodian_networks'
     * service key to 'dataProviderColl', but the `filters` table (and FE
     * payloads) actually use the literal string 'datacustodiannetwork' —
     * meaning this could never have resolved. Confirmed against live DB rows.
     */
    public function test_returns_collection_name_for_each_data_custodian_network_facet_field(): void
    {
        $provider = new HDRUK();
        $collection = (new DataProviderColl())->searchableAs();

        foreach (['publisherNames', 'datasetTitles'] as $field) {
            $this->assertEquals($collection, $provider->collectionForFacetableFilter('datacustodiannetwork', $field));
        }
    }

    public function test_returns_null_for_the_old_incorrect_data_custodian_network_filter_type(): void
    {
        $provider = new HDRUK();

        $this->assertNull($provider->collectionForFacetableFilter('dataProviderColl', 'publisherNames'));
    }

    // -------------------------------------------------------------------------
    // collectionForFacetableFilter — tier-3 fields now in DatasetVersion
    // -------------------------------------------------------------------------

    public function test_returns_collection_for_collectionNames_filter_field(): void
    {
        $provider = new HDRUK();

        $this->assertEquals(
            (new DatasetVersion())->searchableAs(),
            $provider->collectionForFacetableFilter('dataset', 'collectionNames')
        );
    }

    public function test_returns_collection_for_dataProviderColl_filter_field(): void
    {
        $provider = new HDRUK();

        $this->assertEquals(
            (new DatasetVersion())->searchableAs(),
            $provider->collectionForFacetableFilter('dataset', 'dataProviderColl')
        );
    }

    public function test_returns_collection_for_dataUseTitles_filter_field(): void
    {
        $provider = new HDRUK();

        $this->assertEquals(
            (new DatasetVersion())->searchableAs(),
            $provider->collectionForFacetableFilter('dataset', 'dataUseTitles')
        );
    }

    /**
     * The old test comment said "not yet flattened" — that is now stale.
     * collectionNames (plural) IS a facet field; collectionName (singular,
     * no 's') is the wrong key and correctly returns null.
     */
    public function test_returns_null_for_collectionName_singular_which_is_not_a_facet_field(): void
    {
        $provider = new HDRUK();

        $this->assertNull($provider->collectionForFacetableFilter('dataset', 'collectionName'));
    }

    // -------------------------------------------------------------------------
    // search() — nested filters shape: filters: { [type]: { [field]: "a|b" } }
    // -------------------------------------------------------------------------

    /**
     * Mocks TypesenseService::multiSearch(), asserting on the full $searches
     * array passed to it. Returns as many empty result stubs as searches
     * were sent, so callers only asserting on request shape don't need to
     * hand-craft a matching response.
     */
    /**
     * HDRUK dataset searches always carry a trailing partnerContext clause.
     * It is stripped before $searchesMatcher sees the searches, so filter-
     * building tests assert only their own clauses; the partner-scoping tests
     * pass $stripPartnerClause = false to assert it directly.
     */
    private function mockTypesenseServiceExpectingSearches(
        callable $searchesMatcher,
        bool $stripPartnerClause = true,
    ): void {
        $matcher = $stripPartnerClause
            ? fn ($searches) => $searchesMatcher(array_map([$this, 'withoutPartnerClause'], $searches))
            : $searchesMatcher;

        $mockService = Mockery::mock(TypesenseService::class);
        $mockService->shouldReceive('multiSearch')
            ->once()
            ->with(Mockery::on($matcher))
            ->andReturnUsing(fn ($searches) => [
                'results' => array_fill(0, count($searches), ['found' => 0, 'hits' => [], 'facet_counts' => []]),
            ]);

        $this->app->instance(TypesenseService::class, $mockService);
    }

    private function withoutPartnerClause(array $search): array
    {
        if (!isset($search['filter_by'])) {
            return $search;
        }

        $clauses = array_filter(
            explode(' && ', $search['filter_by']),
            fn ($clause) => !str_starts_with($clause, 'partnerContext:='),
        );

        if ($clauses === []) {
            unset($search['filter_by']);
        } else {
            $search['filter_by'] = implode(' && ', $clauses);
        }

        return $search;
    }

    public function test_search_builds_filter_by_from_nested_filters_shape(): void
    {
        $this->mockTypesenseServiceExpectingSearches(fn ($searches) =>
            ($searches[0]['filter_by'] ?? null) === 'publisherName:=[`Dementia Platform UK`,`International COVID-19 Data Alliance (ICODA)`]');

        (new HDRUK())->search('asthma', 'datasets', [
            'page' => 1,
            'per_page' => 20,
            // Nested under the singular Filter.type value ('dataset'), not
            // the plural service key ('datasets') used elsewhere in $type.
            'filters' => [
                'dataset' => [
                    'publisherName' => ['Dementia Platform UK', 'International COVID-19 Data Alliance (ICODA)'],
                ],
            ],
        ]);
    }

    public function test_search_ignores_filters_nested_under_a_different_type(): void
    {
        $this->mockTypesenseServiceExpectingSearches(fn ($searches) =>
            !array_key_exists('filter_by', $searches[0]));

        (new HDRUK())->search('asthma', 'datasets', [
            'filters' => [
                'tool' => [
                    'license' => ['MIT'],
                ],
            ],
        ]);
    }

    public function test_search_ignores_populationSize_filter_with_no_active_range(): void
    {
        // {includeUnreported: false} alone is the FE default state (slider not
        // moved). It must not produce a filter clause — doing so would silently
        // exclude the 600+ datasets where population size is not reported even
        // before the user has interacted with the slider.
        $this->mockTypesenseServiceExpectingSearches(fn ($searches) =>
            !array_key_exists('filter_by', $searches[0]));

        (new HDRUK())->search('asthma', 'datasets', [
            'filters' => [
                'dataset' => [
                    'populationSize' => ['includeUnreported' => false],
                    'sampleAvailability' => [],
                ],
            ],
        ]);
    }

    // -------------------------------------------------------------------------
    // Boolean facet fields — Typesense needs a bare `field:=true`, not the
    // quoted-array syntax used for string facets (which silently matches
    // zero rows against a bool field instead of erroring).
    // -------------------------------------------------------------------------

    public function test_search_builds_a_bare_unquoted_clause_for_boolean_facet_fields(): void
    {
        $this->mockTypesenseServiceExpectingSearches(fn ($searches) =>
            ($searches[0]['filter_by'] ?? null) === 'containsBioSamples:=true');

        (new HDRUK())->search('asthma', 'datasets', [
            'filters' => ['dataset' => ['containsBioSamples' => ['true']]],
        ]);
    }

    /**
     * Regression: the real FE payload sends a literal JSON boolean inside the
     * array (isCohortDiscovery: [true]), not a pre-stringified "true".
     * normalizeFilterValues() used to only keep array elements that were
     * already strings, silently dropping a literal `true`/`false` and
     * leaving the search completely unfiltered.
     */
    public function test_search_builds_boolean_clause_from_a_literal_json_boolean_in_the_array(): void
    {
        $this->mockTypesenseServiceExpectingSearches(fn ($searches) =>
            ($searches[0]['filter_by'] ?? null) === 'isCohortDiscovery:=true');

        (new HDRUK())->search('asthma', 'datasets', [
            'filters' => ['dataset' => ['isCohortDiscovery' => [true]]],
        ]);
    }

    public function test_search_builds_false_clause_from_a_literal_json_boolean_in_the_array(): void
    {
        $this->mockTypesenseServiceExpectingSearches(fn ($searches) =>
            ($searches[0]['filter_by'] ?? null) === 'isCohortDiscovery:=false');

        (new HDRUK())->search('asthma', 'datasets', [
            'filters' => ['dataset' => ['isCohortDiscovery' => [false]]],
        ]);
    }

    public function test_search_builds_false_boolean_clause_correctly(): void
    {
        $this->mockTypesenseServiceExpectingSearches(fn ($searches) =>
            ($searches[0]['filter_by'] ?? null) === 'isCohortDiscovery:=false');

        (new HDRUK())->search('asthma', 'datasets', [
            'filters' => ['dataset' => ['isCohortDiscovery' => ['false']]],
        ]);
    }

    public function test_search_ignores_boolean_filter_when_both_values_selected(): void
    {
        // Selecting both true and false is equivalent to no filter at all.
        $this->mockTypesenseServiceExpectingSearches(fn ($searches) =>
            !array_key_exists('filter_by', $searches[0]));

        (new HDRUK())->search('asthma', 'datasets', [
            'filters' => ['dataset' => ['isCohortDiscovery' => ['true', 'false']]],
        ]);
    }

    public function test_search_ignores_invalid_boolean_value(): void
    {
        $this->mockTypesenseServiceExpectingSearches(fn ($searches) =>
            !array_key_exists('filter_by', $searches[0]));

        (new HDRUK())->search('asthma', 'datasets', [
            'filters' => ['dataset' => ['isCohortDiscovery' => ['maybe']]],
        ]);
    }

    // -------------------------------------------------------------------------
    // Checkbox-style boolean filters — sent as a flat top-level query param
    // (?isCohortDiscovery=isCohortDiscovery), not nested under `filters` like
    // the multi-select facets. Present (any value) means true; absent means
    // no filter at all.
    // -------------------------------------------------------------------------

    public function test_search_treats_flat_top_level_param_as_true_for_boolean_field(): void
    {
        $this->mockTypesenseServiceExpectingSearches(fn ($searches) =>
            ($searches[0]['filter_by'] ?? null) === 'isCohortDiscovery:=true');

        (new HDRUK())->search('asthma', 'datasets', [
            'isCohortDiscovery' => 'isCohortDiscovery',
        ]);
    }

    public function test_search_combines_multiple_flat_boolean_params(): void
    {
        $this->mockTypesenseServiceExpectingSearches(fn ($searches) =>
            ($searches[0]['filter_by'] ?? null) === 'containsBioSamples:=true && isCohortDiscovery:=true');

        (new HDRUK())->search('asthma', 'datasets', [
            'containsBioSamples' => 'containsBioSamples',
            'isCohortDiscovery' => 'isCohortDiscovery',
        ]);
    }

    public function test_search_applies_no_filter_when_flat_boolean_param_is_absent(): void
    {
        $this->mockTypesenseServiceExpectingSearches(fn ($searches) =>
            !array_key_exists('filter_by', $searches[0]));

        (new HDRUK())->search('asthma', 'datasets', [
            'dataType' => '',
            'dataSubType' => '',
        ]);
    }

    /**
     * Regression: the FE's unchecked state isn't always a fully absent key —
     * it can be present with an empty string (?isCohortDiscovery=). An
     * earlier version of this fix checked array_key_exists() only, which
     * treated an empty-string "unchecked" param as true, incorrectly
     * combining it with any other genuinely-checked boolean filter.
     */
    public function test_search_treats_present_but_empty_flat_param_as_unchecked(): void
    {
        $this->mockTypesenseServiceExpectingSearches(fn ($searches) =>
            ($searches[0]['filter_by'] ?? null) === 'containsBioSamples:=true');

        (new HDRUK())->search('asthma', 'datasets', [
            'isCohortDiscovery' => '',
            'containsBioSamples' => 'containsBioSamples',
        ]);
    }

    public function test_search_prefers_nested_filters_shape_over_flat_param_when_both_present(): void
    {
        // Nested (explicit array) takes precedence — the flat-param fallback
        // only kicks in when the nested lookup found nothing.
        $this->mockTypesenseServiceExpectingSearches(fn ($searches) =>
            ($searches[0]['filter_by'] ?? null) === 'isCohortDiscovery:=false');

        (new HDRUK())->search('asthma', 'datasets', [
            'isCohortDiscovery' => 'isCohortDiscovery',
            'filters' => ['dataset' => ['isCohortDiscovery' => ['false']]],
        ]);
    }

    public function test_search_reads_per_page_from_request_params(): void
    {
        $this->mockTypesenseServiceExpectingSearches(fn ($searches) => $searches[0]['per_page'] === 45);

        (new HDRUK())->search('asthma', 'datasets', ['per_page' => 45]);
    }

    public function test_search_defaults_per_page_to_20_when_absent(): void
    {
        $this->mockTypesenseServiceExpectingSearches(fn ($searches) => $searches[0]['per_page'] === 20);

        (new HDRUK())->search('asthma', 'datasets', []);
    }

    public function test_search_sets_a_drop_tokens_threshold_so_multi_term_queries_dont_stop_at_the_first_match(): void
    {
        // Typesense's default (1) stops widening a query as soon as ANY result is
        // found, so a query spanning two unrelated terms (e.g. pasted from two
        // different datasets' metadata) would only ever surface whichever term
        // matched best. Regression test for that behaviour.
        $this->mockTypesenseServiceExpectingSearches(
            fn ($searches) => ($searches[0]['drop_tokens_threshold'] ?? null) === 15
        );

        (new HDRUK())->search('term one, term two', 'datasets', []);
    }

    public function test_search_randomises_order_for_an_empty_query_with_default_sort(): void
    {
        $this->mockTypesenseServiceExpectingSearches(
            fn ($searches) => ($searches[0]['sort_by'] ?? null) === '_rand():asc'
        );

        (new HDRUK())->search('', 'datasets', []);
    }

    public function test_search_randomises_order_for_an_empty_query_with_explicit_score_sort(): void
    {
        $this->mockTypesenseServiceExpectingSearches(
            fn ($searches) => ($searches[0]['sort_by'] ?? null) === '_rand():asc'
        );

        (new HDRUK())->search('', 'datasets', ['sort' => 'score:desc']);
    }

    public function test_search_randomises_order_for_an_empty_query_with_biosample_filter(): void
    {
        $this->mockTypesenseServiceExpectingSearches(
            fn ($searches) => ($searches[0]['sort_by'] ?? null) === '_rand():asc'
                && ($searches[0]['filter_by'] ?? null) === 'containsBioSamples:=true'
        );

        (new HDRUK())->search('', 'datasets', ['containsBioSamples' => 'containsBioSamples']);
    }

    public function test_search_does_not_randomise_order_for_an_empty_query_with_field_sort(): void
    {
        $this->mockTypesenseServiceExpectingSearches(
            fn ($searches) => !array_key_exists('sort_by', $searches[0])
        );

        (new HDRUK())->search('', 'datasets', ['sort' => 'title:asc']);
    }

    public function test_search_does_not_randomise_order_for_a_text_query(): void
    {
        $this->mockTypesenseServiceExpectingSearches(
            fn ($searches) => !array_key_exists('sort_by', $searches[0])
        );

        (new HDRUK())->search('asthma', 'datasets', []);
    }

    // -------------------------------------------------------------------------
    // Highlighting — restores the search-term highlighting the old
    // Elasticsearch-backed search provided (GAT-9576 follow-up), lost when
    // Typesense search stopped requesting/passing through highlight data.
    // -------------------------------------------------------------------------

    public function test_search_requests_highlighting_on_abstract_and_description_with_matching_tags(): void
    {
        $this->mockTypesenseServiceExpectingSearches(fn ($searches) =>
            ($searches[0]['highlight_fields'] ?? null) === 'abstract,description'
            && ($searches[0]['highlight_start_tag'] ?? null) === '<em>'
            && ($searches[0]['highlight_end_tag'] ?? null) === '</em>'
            && ($searches[0]['num_typos'] ?? null) === 2);

        (new HDRUK())->search('asthma', 'datasets', []);
    }

    /**
     * mapHitsToElastic()/mapHighlightToElastic() are private — the response
     * they build only reaches a public seam after going through a Hydrator,
     * which requires real DB-backed models for every hit (it drops any hit
     * it can't resolve). Reflection is the appropriate tool here: it tests
     * the mapping logic itself, without standing up dataset/team/version
     * fixtures purely to satisfy an unrelated hydration step.
     */
    private function invokeMapHitsToElastic(array $typesenseHits, string $type = 'datasets'): array
    {
        $method = new \ReflectionMethod(HDRUK::class, 'mapHitsToElastic');
        $method->setAccessible(true);

        return $method->invoke(new HDRUK(), $typesenseHits, $type);
    }

    public function test_maps_typesense_highlight_into_elastic_shaped_response(): void
    {
        $mapped = $this->invokeMapHitsToElastic([
            [
                'text_match' => 12345,
                'document' => ['id' => '1', 'dataset_id' => '99'],
                'highlight' => [
                    'abstract' => ['snippet' => 'a study of <em>tumour</em> growth'],
                    'description' => ['snippet' => 'no match here'],
                ],
            ],
        ]);

        $this->assertSame(
            ['abstract' => ['a study of <em>tumour</em> growth'], 'description' => ['no match here']],
            $mapped[0]['highlight'] ?? null,
        );
    }

    public function test_omits_highlight_field_when_typesense_returns_no_highlight_for_it(): void
    {
        $mapped = $this->invokeMapHitsToElastic([
            [
                'text_match' => 1,
                'document' => ['id' => '1', 'dataset_id' => '99'],
                'highlight' => [],
            ],
        ]);

        $this->assertSame([], $mapped[0]['highlight'] ?? null);
    }

    public function test_maps_highlight_as_empty_array_when_typesense_omits_the_key_entirely(): void
    {
        $mapped = $this->invokeMapHitsToElastic([
            [
                'text_match' => 1,
                'document' => ['id' => '1', 'dataset_id' => '99'],
            ],
        ]);

        $this->assertSame([], $mapped[0]['highlight'] ?? null);
    }

    // -------------------------------------------------------------------------
    // Multi-select faceting — a field's own filter must not collapse its own
    // facet counts down to just the selected value(s).
    // -------------------------------------------------------------------------

    public function test_search_issues_an_unfiltered_exclusion_query_for_a_self_filtered_facet_field(): void
    {
        // Reproduces the reported bug: selecting "SAIL" for publisherName
        // must not shrink publisherName's own facet options down to SAIL.
        // 1 main + 1 exclusion for publisherName + 12 fixed extra (2 date range + 10 pop buckets) = 14
        $this->mockTypesenseServiceExpectingSearches(fn ($searches) =>
            count($searches) === 14
            && ($searches[0]['filter_by'] ?? null) === 'publisherName:=[`SAIL`]'
            && ($searches[1]['facet_by'] ?? null) === 'publisherName'
            && ($searches[1]['per_page'] ?? null) === 0
            && !array_key_exists('filter_by', $searches[1]));

        (new HDRUK())->search('asthma', 'datasets', [
            'filters' => ['dataset' => ['publisherName' => ['SAIL']]],
        ]);
    }

    public function test_search_exclusion_query_keeps_other_fields_filters(): void
    {
        // With two active filters, publisherName's exclusion query must keep
        // dataType's clause (and vice versa) — only the field's own clause
        // is dropped from its own exclusion query.
        $this->mockTypesenseServiceExpectingSearches(function ($searches) {
            // 1 main + 2 exclusions (one per filtered field) + 12 fixed extra = 15
            if (count($searches) !== 15) {
                return false;
            }

            $byFacet = collect($searches)->skip(1)->take(2)->keyBy('facet_by');

            return ($searches[0]['filter_by'] ?? null) === 'publisherName:=[`SAIL`] && dataType:=[`Registry`]'
                && ($byFacet['publisherName']['filter_by'] ?? null) === 'dataType:=[`Registry`]'
                && ($byFacet['dataType']['filter_by'] ?? null) === 'publisherName:=[`SAIL`]';
        });

        (new HDRUK())->search('asthma', 'datasets', [
            'filters' => [
                'dataset' => [
                    'publisherName' => ['SAIL'],
                    'dataType' => ['Registry'],
                ],
            ],
        ]);
    }

    public function test_search_does_not_issue_exclusion_queries_for_unfiltered_facet_fields(): void
    {
        // dataType has no active filter of its own, so it needs no exclusion
        // query — only publisherName (the filtered field) does.
        // 1 main + 1 exclusion + 12 fixed extra (2 date range + 10 pop buckets) = 14.
        // If dataType had wrongly also got an exclusion, count would be 15.
        $this->mockTypesenseServiceExpectingSearches(fn ($searches) => count($searches) === 14);

        (new HDRUK())->search('asthma', 'datasets', [
            'filters' => ['dataset' => ['publisherName' => ['SAIL']]],
        ]);
    }

    // -------------------------------------------------------------------------
    // Date range filters — startDate/endDate carry a {from, to} object, not an
    // array of strings. The ordering bug in buildFilterClauses() meant these
    // were always silently dropped before the isDateRangeField check ran.
    // -------------------------------------------------------------------------

    public function test_search_builds_startDate_clause_from_to_bound(): void
    {
        // Overlap semantics: dataset covers query window when
        // dataset.startDate <= query.to
        $this->mockTypesenseServiceExpectingSearches(
            fn ($searches) =>
            str_contains($searches[0]['filter_by'] ?? '', 'startDate:<=')
        );

        (new HDRUK())->search('*', 'datasets', [
            'filters' => ['dataset' => ['startDate' => ['to' => '2023-12-31']]],
        ]);
    }

    public function test_search_builds_endDate_clause_from_from_bound(): void
    {
        // Overlap semantics: dataset covers query window when
        // dataset.endDate >= query.from
        $this->mockTypesenseServiceExpectingSearches(
            fn ($searches) =>
            str_contains($searches[0]['filter_by'] ?? '', 'endDate:>=')
        );

        (new HDRUK())->search('*', 'datasets', [
            'filters' => ['dataset' => ['endDate' => ['from' => '2020-01-01']]],
        ]);
    }

    public function test_search_includes_correct_timestamps_in_date_range_clauses(): void
    {
        $toTs   = strtotime('2023-12-31');
        $fromTs = strtotime('2020-01-01');

        $this->mockTypesenseServiceExpectingSearches(
            fn ($searches) =>
            ($searches[0]['filter_by'] ?? null) === "startDate:<={$toTs} && endDate:>={$fromTs}"
        );

        (new HDRUK())->search('*', 'datasets', [
            'filters' => ['dataset' => [
                'startDate' => ['to' => '2023-12-31'],
                'endDate'   => ['from' => '2020-01-01'],
            ]],
        ]);
    }

    public function test_search_ignores_startDate_filter_when_to_bound_is_absent(): void
    {
        // A {from} bound only makes no sense for startDate overlap — no clause.
        $this->mockTypesenseServiceExpectingSearches(fn ($searches) =>
            !array_key_exists('filter_by', $searches[0]));

        (new HDRUK())->search('*', 'datasets', [
            'filters' => ['dataset' => ['startDate' => ['from' => '2020-01-01']]],
        ]);
    }

    public function test_search_ignores_endDate_filter_when_from_bound_is_absent(): void
    {
        $this->mockTypesenseServiceExpectingSearches(fn ($searches) =>
            !array_key_exists('filter_by', $searches[0]));

        (new HDRUK())->search('*', 'datasets', [
            'filters' => ['dataset' => ['endDate' => ['to' => '2023-12-31']]],
        ]);
    }

    public function test_search_ignores_date_filter_when_value_is_not_an_array(): void
    {
        $this->mockTypesenseServiceExpectingSearches(fn ($searches) =>
            !array_key_exists('filter_by', $searches[0]));

        (new HDRUK())->search('*', 'datasets', [
            'filters' => ['dataset' => ['startDate' => '2023-12-31']],
        ]);
    }

    public function test_search_ignores_date_filter_when_value_is_empty_array(): void
    {
        $this->mockTypesenseServiceExpectingSearches(fn ($searches) =>
            !array_key_exists('filter_by', $searches[0]));

        (new HDRUK())->search('*', 'datasets', [
            'filters' => ['dataset' => ['startDate' => []]],
        ]);
    }

    public function test_search_uses_exclusion_result_facet_counts_for_the_self_filtered_field(): void
    {
        $mockService = Mockery::mock(TypesenseService::class);
        $mockService->shouldReceive('multiSearch')
            ->once()
            ->andReturn([
                'results' => [
                    [
                        'found' => 7,
                        'hits' => [],
                        // Main (filtered) query only "sees" SAIL, since the
                        // result set itself is restricted to SAIL rows.
                        'facet_counts' => [
                            ['field_name' => 'publisherName', 'counts' => [
                                ['value' => 'SAIL', 'count' => 7],
                            ]],
                        ],
                    ],
                    [
                        // Exclusion query: every publisherName option, as if
                        // publisherName's own filter weren't applied.
                        'facet_counts' => [
                            ['field_name' => 'publisherName', 'counts' => [
                                ['value' => 'PIONEER: HDR UK Health Da...', 'count' => 16],
                                ['value' => 'SAIL', 'count' => 7],
                                ['value' => 'Tissue directory', 'count' => 2],
                            ]],
                        ],
                    ],
                ],
            ]);

        $this->app->instance(TypesenseService::class, $mockService);

        $result = (new HDRUK())->search('asthma', 'datasets', [
            'filters' => ['dataset' => ['publisherName' => ['SAIL']]],
        ]);

        $this->assertEquals(
            ['PIONEER: HDR UK Health Da...' => 16, 'SAIL' => 7, 'Tissue directory' => 2],
            collect($result['aggregations']['publisherName']['buckets'])->pluck('doc_count', 'key')->all()
        );
    }

    public function test_search_via_typesense_filters_by_flagged_partner_contexts(): void
    {
        Feature::deactivate(array_values(PartnerContext::CROSS_CONTEXT_FLAGS));
        Feature::activate('RenderSchemaCRUK');

        $this->mockTypesenseServiceExpectingSearches(fn ($searches) =>
            ($searches[0]['filter_by'] ?? null) === 'partnerContext:=[`HDRUK`,`CRUK`]', false);

        (new HDRUK())->search('asthma', 'datasets', []);
    }

    public function test_search_via_typesense_filters_hdruk_to_itself_when_no_flags_are_active(): void
    {
        Feature::deactivate(array_values(PartnerContext::CROSS_CONTEXT_FLAGS));

        $this->mockTypesenseServiceExpectingSearches(fn ($searches) =>
            ($searches[0]['filter_by'] ?? null) === 'partnerContext:=`HDRUK`', false);

        (new HDRUK())->search('asthma', 'datasets', []);
    }

    /**
     * The ABPI landing page scopes on partnerContext. The caller's filter is
     * ANDed with the partner scope, so it can narrow results but never read a
     * context whose flag is off (ABPI is embargoed until RenderSchemaABPI).
     */
    public function test_a_partner_context_filter_cannot_escape_the_partner_scope(): void
    {
        Feature::deactivate(array_values(PartnerContext::CROSS_CONTEXT_FLAGS));

        $this->mockTypesenseServiceExpectingSearches(fn ($searches) =>
            ($searches[0]['filter_by'] ?? null) === 'partnerContext:=[`ABPI`] && partnerContext:=`HDRUK`', false);

        (new HDRUK())->search('', 'datasets', [
            'filters' => ['dataset' => ['partnerContext' => ['ABPI']]],
        ]);
    }

    /**
     * ABPI entries are listed on their own page only: with the flag on, the
     * general search still leaves them out.
     */
    public function test_general_search_leaves_out_contexts_listed_on_their_own_page(): void
    {
        Feature::deactivate(array_values(PartnerContext::CROSS_CONTEXT_FLAGS));
        Feature::activate(['RenderSchemaCRUK', 'RenderSchemaABPI']);

        $this->mockTypesenseServiceExpectingSearches(fn ($searches) =>
            ($searches[0]['filter_by'] ?? null) === 'partnerContext:=[`HDRUK`,`CRUK`]', false);

        (new HDRUK())->search('asthma', 'datasets', []);
    }

    public function test_a_search_filtered_to_an_own_page_context_reads_it_when_flagged(): void
    {
        Feature::deactivate(array_values(PartnerContext::CROSS_CONTEXT_FLAGS));
        Feature::activate('RenderSchemaABPI');

        $this->mockTypesenseServiceExpectingSearches(fn ($searches) =>
            ($searches[0]['filter_by'] ?? null) === 'partnerContext:=[`ABPI`] && partnerContext:=[`HDRUK`,`ABPI`]', false);

        (new HDRUK())->search('', 'datasets', [
            'filters' => ['dataset' => ['partnerContext' => ['ABPI']]],
        ]);
    }

    public function test_search_filters_on_abpi_answers(): void
    {
        $this->mockTypesenseServiceExpectingSearches(fn ($searches) =>
            ($searches[0]['filter_by'] ?? null) === 'abpiTherapeuticArea:=[`Oncology`] && abpiIndustryAccess:=[`Yes`,`Uncertain`]');

        (new HDRUK())->search('', 'datasets', [
            'filters' => ['dataset' => [
                'abpiTherapeuticArea' => ['Oncology'],
                'abpiIndustryAccess' => ['Yes', 'Uncertain'],
            ]],
        ]);
    }

    public function test_dataset_facet_and_filter_config_match_the_collection_schema(): void
    {
        $fields = collect((new DatasetVersion())->typesenseCollectionSchema()['fields'])->keyBy('name');
        $partnerFacets = app(PartnerExtensions::class)->facetFields();

        foreach ([...explode(',', config('typesense.facet_map.datasets')), ...$partnerFacets] as $facet) {
            $this->assertTrue($fields[$facet]['facet'] ?? false, "{$facet} is a facet but not a facet field");
        }
        foreach ([...config('typesense.filterable_map.datasets'), ...$partnerFacets] as $filter) {
            $this->assertTrue($fields->has($filter), "{$filter} is filterable but not in the schema");
        }
    }

    // Partner filters come from the partners' extensions, not core config.
    public function test_dataset_search_facets_on_every_partner_filter(): void
    {
        $this->mockTypesenseServiceExpectingSearches(fn ($searches) =>
            in_array('abpiTherapeuticArea', explode(',', $searches[0]['facet_by'] ?? ''), true)
            && in_array('abpiIndustryAccess', explode(',', $searches[0]['facet_by'] ?? ''), true));

        (new HDRUK())->search('', 'datasets', []);
    }

    public function test_core_search_config_names_no_partner_fields(): void
    {
        $this->assertEmpty(preg_grep('/^abpi/', explode(',', config('typesense.facet_map.datasets'))));
        $this->assertEmpty(preg_grep('/^abpi/', config('typesense.filterable_map.datasets')));
    }

    public function test_search_via_typesense_ands_the_advanced_clause_with_facet_filters(): void
    {
        $this->mockTypesenseServiceExpectingSearches(fn ($searches) =>
            ($searches[0]['filter_by'] ?? null)
                === 'publisherName:=[`SAIL`] && ((waveType:=[`Sub-study`]) || (isLongitudinal:=true))');

        (new HDRUK())->search('asthma', 'datasets', [
            'filters' => ['dataset' => ['publisherName' => ['SAIL']]],
            'advanced' => [
                'match' => 'any',
                'rules' => [
                    ['field' => 'waveType', 'op' => 'any', 'values' => ['Sub-study']],
                    ['field' => 'isLongitudinal', 'op' => 'is', 'value' => true],
                ],
            ],
        ]);
    }

    public function test_search_via_typesense_keeps_the_advanced_clause_in_facet_exclusion_queries(): void
    {
        // The publisherName facet's own exclusion query drops its clause but
        // must still be scoped to the advanced result set.
        $this->mockTypesenseServiceExpectingSearches(fn ($searches) =>
            ($searches[1]['filter_by'] ?? null) === '((isLongitudinal:=true))'
                && ($searches[1]['facet_by'] ?? null) === 'publisherName');

        (new HDRUK())->search('asthma', 'datasets', [
            'filters' => ['dataset' => ['publisherName' => ['SAIL']]],
            'advanced' => ['rules' => [['field' => 'isLongitudinal', 'op' => 'is', 'value' => true]]],
        ]);
    }

    public function test_search_via_typesense_keeps_advanced_or_inside_the_partner_scope(): void
    {
        Feature::deactivate(array_values(PartnerContext::CROSS_CONTEXT_FLAGS));

        $this->mockTypesenseServiceExpectingSearches(fn ($searches) =>
            ($searches[0]['filter_by'] ?? null)
                === '((isLongitudinal:=true) || (isFamilyBased:=true)) && partnerContext:=`HDRUK`', false);

        (new HDRUK())->search('asthma', 'datasets', [
            'advanced' => [
                'match' => 'any',
                'rules' => [
                    ['field' => 'isLongitudinal', 'op' => 'is', 'value' => true],
                    ['field' => 'isFamilyBased', 'op' => 'is', 'value' => true],
                ],
            ],
        ]);
    }

    private function getSearchAnalyticsData(LogSearchAnalytics $job): SearchAnalyticsData
    {
        $property = (new \ReflectionClass($job))->getProperty('data');
        $property->setAccessible(true);

        return $property->getValue($job);
    }

    public function test_search_via_typesense_dispatches_log_search_analytics_for_datasets(): void
    {
        $this->mockTypesenseServiceExpectingSearches(fn ($searches) => true);

        (new HDRUK())->search('asthma', 'datasets', ['dataSource' => 'ARDC']);

        Queue::assertPushed(LogSearchAnalytics::class, function ($job) {
            $data = $this->getSearchAnalyticsData($job);

            return $data->entityType === 'datasets'
                && $data->searchTerm === 'asthma'
                && $data->dataSource === 'ARDC';
        });
    }

    public function test_search_via_typesense_dispatches_log_search_analytics_for_a_non_dataset_type(): void
    {
        $this->mockTypesenseServiceExpectingSearches(fn ($searches) => true);

        (new HDRUK())->search('nlp', 'tools', []);

        Queue::assertPushed(LogSearchAnalytics::class, function ($job) {
            $data = $this->getSearchAnalyticsData($job);

            return $data->entityType === 'tools' && $data->searchTerm === 'nlp';
        });
    }

    public function test_search_via_typesense_defaults_data_source_to_hdruk_when_absent(): void
    {
        $this->mockTypesenseServiceExpectingSearches(fn ($searches) => true);

        (new HDRUK())->search('asthma', 'datasets', []);

        Queue::assertPushed(LogSearchAnalytics::class, function ($job) {
            return $this->getSearchAnalyticsData($job)->dataSource === 'HDRUK';
        });
    }

    public function test_search_via_typesense_total_discounts_hits_dropped_by_hydration(): void
    {
        // Two hits on this page point at datasets with no DB record, so the
        // hydrator drops them; the total must not keep counting them.
        $mockService = Mockery::mock(TypesenseService::class);
        $mockService->shouldReceive('multiSearch')
            ->once()
            ->andReturnUsing(fn ($searches) => [
                'results' => array_merge(
                    [[
                        'found' => 5,
                        'hits' => [
                            ['document' => ['id' => 'a', 'dataset_id' => 999998]],
                            ['document' => ['id' => 'b', 'dataset_id' => 999999]],
                        ],
                        'facet_counts' => [],
                    ]],
                    array_fill(0, count($searches) - 1, ['found' => 0, 'hits' => [], 'facet_counts' => []]),
                ),
            ]);
        $this->app->instance(TypesenseService::class, $mockService);

        $result = (new HDRUK())->search('', 'datasets', ['page' => 1, 'per_page' => 25]);

        $this->assertSame([], $result['hits']);
        $this->assertSame(3, $result['total']);
    }

    // -------------------------------------------------------------------------
    // variables: datasets must hold variables matching every term
    // -------------------------------------------------------------------------

    /** Stands in for the variable index, returning $ids for any terms. */
    private function mockVariableSearch(array $ids, ?array &$terms = null): void
    {
        $mock = Mockery::mock(VariableSearch::class);
        $mock->shouldReceive('matchingDatasetIds')
            ->once()
            ->andReturnUsing(function (array $sent) use ($ids, &$terms) {
                $terms = $sent;

                return $ids;
            });

        $this->app->instance(VariableSearch::class, $mock);
    }

    private function expectNoVariableSearch(): void
    {
        $mock = Mockery::mock(VariableSearch::class);
        $mock->shouldNotReceive('matchingDatasetIds');

        $this->app->instance(VariableSearch::class, $mock);
    }

    public function test_search_without_variables_adds_no_clause_and_never_searches_variables(): void
    {
        $this->expectNoVariableSearch();
        $this->mockTypesenseServiceExpectingSearches(fn ($searches) =>
            ($searches[0]['filter_by'] ?? null) === 'publisherName:=[`SAIL`]');

        (new HDRUK())->search('asthma', 'datasets', [
            'filters' => ['dataset' => ['publisherName' => ['SAIL']]],
        ]);
    }

    public function test_search_with_empty_variables_adds_no_clause(): void
    {
        $this->expectNoVariableSearch();
        $this->mockTypesenseServiceExpectingSearches(fn ($searches) =>
            !array_key_exists('filter_by', $searches[0]));

        (new HDRUK())->search('asthma', 'datasets', ['variables' => []]);
    }

    public function test_search_ands_the_variables_clause_with_facet_and_advanced_filters(): void
    {
        $this->mockVariableSearch([7, 3], $terms);
        $this->mockTypesenseServiceExpectingSearches(fn ($searches) =>
            ($searches[0]['filter_by'] ?? null)
                === 'publisherName:=[`SAIL`] && ((isLongitudinal:=true)) && dataset_id:=[7,3]');

        (new HDRUK())->search('pregnancy', 'datasets', [
            'filters' => ['dataset' => ['publisherName' => ['SAIL']]],
            'advanced' => ['rules' => [['field' => 'isLongitudinal', 'op' => 'is', 'value' => true]]],
            'variables' => ['birthweight', 'maternal depression'],
        ]);

        $this->assertSame(['birthweight', 'maternal depression'], $terms);
    }

    public function test_search_with_no_matching_datasets_finds_nothing_rather_than_everything(): void
    {
        // Dropping the clause would widen the search to every dataset.
        $this->mockVariableSearch([]);
        $this->mockTypesenseServiceExpectingSearches(fn ($searches) =>
            ($searches[0]['filter_by'] ?? null) === 'dataset_id:=[0]');

        (new HDRUK())->search('pregnancy', 'datasets', ['variables' => ['birthweight']]);
    }

    public function test_search_keeps_the_variables_clause_in_every_supporting_query(): void
    {
        // Facet exclusion, date-span and population queries must all count
        // within the variable-matched datasets.
        $this->mockVariableSearch([7]);
        $this->mockTypesenseServiceExpectingSearches(function ($searches) {
            foreach ($searches as $search) {
                if (!str_contains($search['filter_by'] ?? '', 'dataset_id:=[7]')) {
                    return false;
                }
            }

            return count($searches) > 1;
        });

        (new HDRUK())->search('pregnancy', 'datasets', [
            'filters' => ['dataset' => ['publisherName' => ['SAIL']]],
            'variables' => ['birthweight'],
        ]);
    }

    public function test_search_keeps_the_variables_clause_inside_the_partner_scope(): void
    {
        Feature::deactivate(array_values(PartnerContext::CROSS_CONTEXT_FLAGS));
        $this->mockVariableSearch([7]);
        $this->mockTypesenseServiceExpectingSearches(fn ($searches) =>
            ($searches[0]['filter_by'] ?? null) === 'dataset_id:=[7] && partnerContext:=`HDRUK`', false);

        (new HDRUK())->search('pregnancy', 'datasets', ['variables' => ['birthweight']]);
    }

    public function test_search_ignores_variables_for_types_other_than_datasets(): void
    {
        $this->expectNoVariableSearch();
        $this->mockTypesenseServiceExpectingSearches(fn ($searches) =>
            !str_contains($searches[0]['filter_by'] ?? '', 'dataset_id'));

        (new HDRUK())->search('nlp', 'tools', ['variables' => ['birthweight']]);
    }

    public function test_search_logs_variable_terms_not_dataset_ids_to_analytics(): void
    {
        $this->mockVariableSearch(range(1, 200));
        $this->mockTypesenseServiceExpectingSearches(fn ($searches) => true);

        (new HDRUK())->search('pregnancy', 'datasets', ['variables' => ['birthweight']]);

        Queue::assertPushed(LogSearchAnalytics::class, function ($job) {
            return $this->getSearchAnalyticsData($job)->filters['variables'] === ['birthweight'];
        });
    }

    public function test_export_applies_the_variables_clause(): void
    {
        $this->mockVariableSearch([7, 3]);
        $mockService = Mockery::mock(TypesenseService::class);
        $mockService->shouldReceive('rawSearch')
            ->once()
            ->with(Mockery::any(), 'pregnancy', Mockery::on(fn ($params) =>
                str_contains($params['filter_by'] ?? '', 'dataset_id:=[7,3]')))
            ->andReturn(['hits' => []]);
        $this->app->instance(TypesenseService::class, $mockService);

        (new HDRUK())->export('pregnancy', 'datasets', ['variables' => ['birthweight']], 100);
    }

    // -------------------------------------------------------------------------
    // semantic: dataset searches with text use the metadata summary search
    // -------------------------------------------------------------------------

    private function enableSemanticSearch(): void
    {
        config([
            'scout.driver' => 'typesense',
            'typesense.summary_embedding_config.enabled' => true,
        ]);
        Feature::activate(HDRUK::SEMANTIC_SEARCH_FLAG);
    }

    /**
     * Stands in for the summary index, returning $ids (best first). Pass
     * $similarities (keyed by id) to choose each dataset's similarity.
     */
    private function mockSemanticSearch(array $ids, ?array &$terms = null, array $similarities = []): void
    {
        $scores = [];
        foreach ($ids as $id) {
            $scores[$id] = $similarities[$id] ?? ['tier' => 'strong', 'distance' => 0.1, 'containsWords' => false];
        }

        $mock = Mockery::mock(MetadataSummarySearch::class);
        $mock->shouldReceive('matchingSimilarities')
            ->once() // used for the filter, the sort and the similarity, asked once
            ->andReturnUsing(function (array $sent) use ($scores, &$terms) {
                $terms = $sent;

                return $scores;
            });

        $this->app->instance(MetadataSummarySearch::class, $mock);
    }

    private function expectNoSemanticSearch(): void
    {
        $mock = Mockery::mock(MetadataSummarySearch::class);
        $mock->shouldNotReceive('matchingSimilarities');
        $mock->shouldNotReceive('matchingDatasetIds');

        $this->app->instance(MetadataSummarySearch::class, $mock);
    }

    /** Typesense returning $datasetIds as the main query's hits, and no highlights. */
    private function mockTypesenseReturningDatasets(array $datasetIds): void
    {
        $hits = array_map(fn (int $id) => ['document' => ['id' => "v{$id}", 'dataset_id' => (string) $id]], $datasetIds);

        $mockService = Mockery::mock(TypesenseService::class);
        $mockService->shouldReceive('multiSearch')->once()
            ->andReturnUsing(fn ($searches) => ['results' => array_merge(
                [['found' => count($hits), 'hits' => $hits, 'facet_counts' => []]],
                array_fill(0, count($searches) - 1, ['found' => 0, 'hits' => [], 'facet_counts' => []]),
            )]);
        $mockService->shouldReceive('rawSearch')->andReturn(['hits' => []]);

        $this->app->instance(TypesenseService::class, $mockService);
    }

    private function invokeWithSimilarity(array $hits, ?array $similarities): array
    {
        $method = new \ReflectionMethod(HDRUK::class, 'withSimilarity');
        $method->setAccessible(true);

        return $method->invoke(new HDRUK, $hits, $similarities);
    }

    // --- similarity on each semantic result -------------------------------

    public function test_keyword_hits_get_no_similarity_field(): void
    {
        // Keyword search has no comparable score, so the field is left out.
        $hits = $this->invokeWithSimilarity([['_id' => '7', '_source' => []]], null);

        $this->assertArrayNotHasKey('similarity', $hits[0]);
    }

    public function test_semantic_hits_carry_their_similarity(): void
    {
        $hits = $this->invokeWithSimilarity(
            [['_id' => '7', '_source' => []], ['_id' => '3', '_source' => []]],
            [
                3 => ['tier' => 'exact', 'distance' => null, 'containsWords' => true],
                7 => ['tier' => 'strong', 'distance' => 0.091, 'containsWords' => false],
            ],
        );

        $this->assertSame(['tier' => 'strong', 'distance' => 0.091, 'containsWords' => false], $hits[0]['similarity']);
        $this->assertSame(['tier' => 'exact', 'distance' => null, 'containsWords' => true], $hits[1]['similarity']);
    }

    public function test_analytics_logs_the_similarity_of_each_result_on_the_page(): void
    {
        $this->enableSemanticSearch();
        $this->mockSemanticSearch([7, 3], similarities: [
            7 => ['tier' => 'strong', 'distance' => 0.091, 'containsWords' => false],
            3 => ['tier' => 'exact', 'distance' => null, 'containsWords' => true],
        ]);
        $this->mockTypesenseReturningDatasets([7, 3]);

        (new HDRUK)->search('maternal mental health', 'datasets', []);

        Queue::assertPushed(LogSearchAnalytics::class, fn ($job) => $this->getSearchAnalyticsData($job)->similarities === [
            ['id' => 7, 'tier' => 'strong', 'distance' => 0.091],
            ['id' => 3, 'tier' => 'exact', 'distance' => null],
        ]);
    }

    public function test_a_keyword_search_logs_no_similarity(): void
    {
        Feature::deactivate(HDRUK::SEMANTIC_SEARCH_FLAG);
        $this->mockTypesenseReturningDatasets([7, 3]);

        (new HDRUK)->search('asthma', 'datasets', []);

        Queue::assertPushed(LogSearchAnalytics::class, fn ($job) => $this->getSearchAnalyticsData($job)->similarities === []);
    }

    public function test_with_the_flag_off_dataset_search_is_keyword_search(): void
    {
        Feature::deactivate(HDRUK::SEMANTIC_SEARCH_FLAG);
        config(['scout.driver' => 'typesense', 'typesense.summary_embedding_config.enabled' => true]);
        $this->expectNoSemanticSearch();
        $this->mockTypesenseServiceExpectingSearches(fn ($searches) =>
            $searches[0]['q'] === 'asthma'
            && !array_key_exists('sort_by', $searches[0])
            && !str_contains($searches[0]['filter_by'] ?? '', 'dataset_id'));

        (new HDRUK())->search('asthma', 'datasets', []);
    }

    public function test_with_the_summary_index_disabled_dataset_search_is_keyword_search(): void
    {
        $this->enableSemanticSearch();
        config(['typesense.summary_embedding_config.enabled' => false]);
        $this->expectNoSemanticSearch();
        $this->mockTypesenseServiceExpectingSearches(fn ($searches) => $searches[0]['q'] === 'asthma');

        (new HDRUK())->search('asthma', 'datasets', []);
    }

    public function test_an_empty_query_stays_random_even_with_semantic_search_on(): void
    {
        $this->enableSemanticSearch();
        $this->expectNoSemanticSearch();
        $this->mockTypesenseServiceExpectingSearches(fn ($searches) =>
            $searches[0]['q'] === '*' && ($searches[0]['sort_by'] ?? null) === '_rand():asc');

        (new HDRUK())->search('', 'datasets', []);
    }

    public function test_other_types_never_use_semantic_search(): void
    {
        $this->enableSemanticSearch();
        $this->expectNoSemanticSearch();
        $this->mockTypesenseServiceExpectingSearches(fn ($searches) => $searches[0]['q'] === 'nlp');

        (new HDRUK())->search('nlp', 'tools', []);
    }

    public function test_a_dataset_search_filters_to_the_semantic_matches(): void
    {
        $this->enableSemanticSearch();
        $this->mockSemanticSearch([7, 3], $terms);
        $this->mockTypesenseServiceExpectingSearches(fn ($searches) =>
            $searches[0]['q'] === '*'
            && ($searches[0]['filter_by'] ?? null) === 'publisherName:=[`SAIL`] && dataset_id:=[7,3]');

        (new HDRUK())->search('  maternal mental health ', 'datasets', [
            'filters' => ['dataset' => ['publisherName' => ['SAIL']]],
        ]);

        $this->assertSame(['maternal mental health'], $terms);
    }

    public function test_no_semantic_match_finds_nothing_rather_than_everything(): void
    {
        $this->enableSemanticSearch();
        $this->mockSemanticSearch([]);
        $this->mockTypesenseServiceExpectingSearches(fn ($searches) =>
            ($searches[0]['filter_by'] ?? null) === 'dataset_id:=[0]');

        (new HDRUK())->search('asthma', 'datasets', []);
    }

    public function test_every_supporting_query_counts_within_the_semantic_matches(): void
    {
        // Facet, date-span and population queries: same datasets, no keyword q.
        $this->enableSemanticSearch();
        $this->mockSemanticSearch([7]);
        $this->mockTypesenseServiceExpectingSearches(function ($searches) {
            foreach ($searches as $search) {
                if (!str_contains($search['filter_by'] ?? '', 'dataset_id:=[7]') || $search['q'] !== '*') {
                    return false;
                }
            }

            return count($searches) > 1;
        });

        (new HDRUK())->search('asthma', 'datasets', [
            'filters' => ['dataset' => ['publisherName' => ['SAIL']]],
        ]);
    }

    public function test_semantic_search_combines_with_variables(): void
    {
        $this->enableSemanticSearch();
        $this->mockVariableSearch([3, 9]);
        $this->mockSemanticSearch([7, 3]);
        $this->mockTypesenseServiceExpectingSearches(fn ($searches) =>
            ($searches[0]['filter_by'] ?? null) === 'dataset_id:=[3,9] && dataset_id:=[7,3]');

        (new HDRUK())->search('asthma', 'datasets', ['variables' => ['bmi']]);
    }

    public function test_semantic_results_come_in_meaning_order(): void
    {
        $this->enableSemanticSearch();
        $this->mockSemanticSearch([7, 3, 12]);
        $this->mockTypesenseServiceExpectingSearches(fn ($searches) =>
            ($searches[0]['sort_by'] ?? null)
                === '_eval([(dataset_id:=7):3,(dataset_id:=3):2,(dataset_id:=12):1]):desc');

        (new HDRUK())->search('asthma', 'datasets', []);
    }

    public function test_an_explicit_sort_overrides_the_meaning_order(): void
    {
        $this->enableSemanticSearch();
        $this->mockSemanticSearch([7, 3]);
        $this->mockTypesenseServiceExpectingSearches(fn ($searches) =>
            !array_key_exists('sort_by', $searches[0]));

        (new HDRUK())->search('asthma', 'datasets', ['sort' => 'title:asc']);
    }

    public function test_only_the_main_query_is_sorted(): void
    {
        $this->enableSemanticSearch();
        $this->mockSemanticSearch([7, 3]);
        $this->mockTypesenseServiceExpectingSearches(fn ($searches) =>
            str_starts_with($searches[0]['sort_by'] ?? '', '_eval(')
            && !str_starts_with($searches[1]['sort_by'] ?? '', '_eval('));

        (new HDRUK())->search('asthma', 'datasets', ['filters' => ['dataset' => ['publisherName' => ['SAIL']]]]);
    }

    public function test_a_failing_summary_index_falls_back_to_keyword_search(): void
    {
        $this->enableSemanticSearch();
        Log::spy();
        $mock = Mockery::mock(MetadataSummarySearch::class);
        $mock->shouldReceive('matchingSimilarities')->once()->andThrow(new \RuntimeException('Typesense timeout'));
        $this->app->instance(MetadataSummarySearch::class, $mock);

        $this->mockTypesenseServiceExpectingSearches(fn ($searches) =>
            $searches[0]['q'] === 'asthma'
            && !str_contains($searches[0]['filter_by'] ?? '', 'dataset_id')
            && !array_key_exists('sort_by', $searches[0]));

        (new HDRUK())->search('asthma', 'datasets', []);

        Log::shouldHaveReceived('warning')->once();
    }

    // --- highlights: the semantic main query has no words to highlight -----

    private function invokeWithKeywordHighlights(array $hits, string $query, TypesenseService $service): array
    {
        $this->app->instance(TypesenseService::class, $service);
        $method = new \ReflectionMethod(HDRUK::class, 'withKeywordHighlights');
        $method->setAccessible(true);

        return $method->invoke(new HDRUK(), $hits, $query, new DatasetVersion());
    }

    /** A Typesense service whose main multiSearch returns $hits on page 1. */
    private function typesenseReturningPage(array $hits): TypesenseService
    {
        $mockService = Mockery::mock(TypesenseService::class);
        $mockService->shouldReceive('multiSearch')
            ->once()
            ->andReturnUsing(fn ($searches) => [
                'results' => array_merge(
                    [['found' => count($hits), 'hits' => $hits, 'facet_counts' => []]],
                    array_fill(0, count($searches) - 1, ['found' => 0, 'hits' => [], 'facet_counts' => []]),
                ),
            ]);

        return $mockService;
    }

    public function test_page_hits_get_todays_keyword_highlights(): void
    {
        $service = Mockery::mock(TypesenseService::class);
        $service->shouldReceive('rawSearch')
            ->once()
            ->with(Mockery::any(), 'asthma', Mockery::on(fn ($params) =>
                $params['filter_by'] === 'dataset_id:=[7,3]'
                && $params['per_page'] === 2
                && $params['highlight_fields'] === 'abstract,description'))
            ->andReturn(['hits' => [
                ['document' => ['dataset_id' => '7'],
                    'highlight' => ['abstract' => ['snippet' => 'childhood <em>asthma</em>']]],
            ]]);

        $hits = $this->invokeWithKeywordHighlights([
            ['document' => ['dataset_id' => '7'], 'highlight' => []],
            ['document' => ['dataset_id' => '3'], 'highlight' => []],
        ], 'asthma', $service);

        $this->assertSame(['abstract' => ['snippet' => 'childhood <em>asthma</em>']], $hits[0]['highlight']);
        $this->assertSame([], $hits[1]['highlight']); // matched by meaning only
    }

    public function test_a_failing_highlight_query_keeps_the_results(): void
    {
        $service = Mockery::mock(TypesenseService::class);
        $service->shouldReceive('rawSearch')->andThrow(new \RuntimeException('down'));

        $hits = $this->invokeWithKeywordHighlights([['document' => ['dataset_id' => '7']]], 'asthma', $service);

        $this->assertCount(1, $hits);
    }

    public function test_no_hits_means_no_highlight_query(): void
    {
        $service = Mockery::mock(TypesenseService::class);
        $service->shouldNotReceive('rawSearch');

        $this->assertSame([], $this->invokeWithKeywordHighlights([], 'asthma', $service));
    }

    public function test_a_semantic_search_asks_for_highlights_for_its_page(): void
    {
        // Wiring: searchViaTypesense() must call the highlight query with the
        // user's text and the ids of the hits on this page.
        $this->enableSemanticSearch();
        $this->mockSemanticSearch([7, 3]);
        $mockService = $this->typesenseReturningPage([
            ['document' => ['id' => 'a', 'dataset_id' => '7']],
            ['document' => ['id' => 'b', 'dataset_id' => '3']],
        ]);
        $mockService->shouldReceive('rawSearch')
            ->once()
            ->with(Mockery::any(), 'asthma', Mockery::on(fn ($params) =>
                $params['filter_by'] === 'dataset_id:=[7,3]'))
            ->andReturn(['hits' => []]);
        $this->app->instance(TypesenseService::class, $mockService);

        (new HDRUK())->search('asthma', 'datasets', []);
    }

    public function test_a_keyword_search_makes_no_highlight_query(): void
    {
        // Regression: keyword hits already carry Typesense's highlights.
        Feature::deactivate(HDRUK::SEMANTIC_SEARCH_FLAG);
        $mockService = $this->typesenseReturningPage([
            ['document' => ['id' => 'a', 'dataset_id' => '7']],
        ]);
        $mockService->shouldNotReceive('rawSearch');
        $this->app->instance(TypesenseService::class, $mockService);

        (new HDRUK())->search('asthma', 'datasets', []);
    }

    // --- analytics log and export -------------------------------------------

    public function test_analytics_logs_that_the_search_was_semantic_not_the_ids(): void
    {
        $this->enableSemanticSearch();
        $this->mockSemanticSearch(range(1, 200));
        $this->mockTypesenseServiceExpectingSearches(fn ($searches) => true);

        (new HDRUK)->search('asthma', 'datasets', []);

        Queue::assertPushed(LogSearchAnalytics::class, function ($job) {
            $data = $this->getSearchAnalyticsData($job);

            return $data->searchTerm === 'asthma' && $data->filters['semantic'] === true;
        });
    }

    public function test_analytics_for_a_keyword_search_has_no_semantic_entry(): void
    {
        // Regression: keyword searches log exactly what they did before.
        Feature::deactivate(HDRUK::SEMANTIC_SEARCH_FLAG);
        $this->mockTypesenseServiceExpectingSearches(fn ($searches) => true);

        (new HDRUK)->search('asthma', 'datasets', []);

        Queue::assertPushed(LogSearchAnalytics::class, function ($job) {
            return ! array_key_exists('semantic', $this->getSearchAnalyticsData($job)->filters);
        });
    }

    public function test_export_uses_the_semantic_matches_in_meaning_order(): void
    {
        // multiSearch, not rawSearch: the id list and sort are too long for a
        // GET query string (Typesense's 4,000-character limit, Step 1c).
        $this->enableSemanticSearch();
        $this->mockSemanticSearch([7, 3]);
        $mockService = Mockery::mock(TypesenseService::class);
        $mockService->shouldNotReceive('rawSearch');
        $mockService->shouldReceive('multiSearch')
            ->once()
            ->with(Mockery::on(fn ($searches) => $searches[0]['q'] === '*'
                && str_contains($searches[0]['filter_by'] ?? '', 'dataset_id:=[7,3]')
                && ($searches[0]['sort_by'] ?? null) === '_eval([(dataset_id:=7):2,(dataset_id:=3):1]):desc'))
            ->andReturn(['results' => [['hits' => []]]]);
        $this->app->instance(TypesenseService::class, $mockService);

        (new HDRUK)->export('asthma', 'datasets', [], 100);
    }

    public function test_a_failed_semantic_export_throws_rather_than_exporting_nothing(): void
    {
        // export() promises to throw on a Typesense failure; multiSearch reports
        // errors inside each result instead of throwing.
        $this->enableSemanticSearch();
        $this->mockSemanticSearch([7]);
        $mockService = Mockery::mock(TypesenseService::class);
        $mockService->shouldReceive('multiSearch')->andReturn(['results' => [['error' => 'boom', 'code' => 500]]]);
        $this->app->instance(TypesenseService::class, $mockService);

        $this->expectException(\RuntimeException::class);
        (new HDRUK)->export('asthma', 'datasets', [], 100);
    }
}
