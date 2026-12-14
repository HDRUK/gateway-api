<?php

namespace App\Services\Search\SearchTraits;

use App\Context\PartnerContext;
use App\Enums\SearchMatch;
use App\Models\DatasetVersion;

/**
 * Finds datasets by the embedded documents they hold (VariableSearch,
 * MetadataSummarySearch). Each term is matched against the documents by
 * meaning (embedding distance) and by its words; datasets are then kept
 * when they match all terms, or any of them.
 *
 * Given dataset ids (the comparison view), it returns exactly those
 * datasets in that order, with an empty list for each term they don't match.
 *
 * The using class provides promoted `$typesense` (TypesenseService) and
 * `$partnerContext` (PartnerContext), configKey(), indexCollection(),
 * queryBy() and matchFields().
 */
trait SearchesEmbeddedDocuments
{
    abstract public static function configKey(): string;

    public static function setting(string $key, mixed $default = null): mixed
    {
        return config(static::configKey().'.'.$key, $default);
    }

    /** The collection searched, e.g. VariableIndex::collectionName(). */
    abstract protected function indexCollection(): string;

    /** Typesense query_by: the text fields, then 'embedding'. */
    abstract protected function queryBy(): string;

    /** The feature's own fields of a matched document, for the response. */
    abstract protected function matchFields(array $document): array;

    /**
     * Typesense exclude_fields: fields left out of each hit.
     */
    protected function excludeFields(): string
    {
        return 'embedding';
    }

    /**
     * @param  string[]  $terms
     * @param  int[]|null  $datasetIds
     */
    public function search(array $terms, SearchMatch $match = SearchMatch::ALL, ?array $datasetIds = null): array
    {
        $terms = array_values($terms);
        [$matches, $details] = $this->collectMatches($terms, $this->baseFilter($datasetIds));

        $ids = $datasetIds !== null
            ? array_values(array_unique(array_map('intval', $datasetIds)))
            : $this->rank($matches, count($terms), $match);

        $ids = array_slice($ids, 0, (int) static::setting('max_datasets', 50));
        $details += $this->datasetDetails(array_values(array_diff($ids, array_keys($details))));
        // Requested ids outside the partner scope (or no longer indexed) drop out.
        $ids = array_values(array_filter($ids, fn (int $id) => isset($details[$id])));

        return [
            'terms' => $terms,
            'match' => $match->value,
            'datasets' => array_map(fn (int $id) => [
                'id' => $id,
                'title' => $details[$id]['title'] ?? null,
                'publisherName' => $details[$id]['publisherName'] ?? null,
                'matches' => array_map(
                    fn (int $termIndex) => $matches[$id][$termIndex] ?? [],
                    array_keys($terms),
                ),
            ], $ids),
        ];
    }

    /**
     * Ids of every dataset, within the partner scope, matching each term,
     * best first. For narrowing another search, so not capped at
     * max_datasets; each term still reaches at most hits_per_term datasets (250 by default).
     *
     * @param  string[]  $terms
     * @return int[]
     */
    public function matchingDatasetIds(array $terms): array
    {
        return array_keys($this->matchingDatasetScores($terms));
    }

    /**
     * The same datasets as matchingDatasetIds(), in the same order, keyed by
     * id, each with how well it matched:
     *   distance       its closest document's distance; with several terms,
     *                  the weakest term's. Null when it matched only by words
     *                  that came back without a distance.
     *   containsWords  every term was found by its words, not only by meaning.
     *
     * @param  string[]  $terms
     * @return array<int, array{distance: float|null, containsWords: bool}>
     */
    public function matchingDatasetScores(array $terms): array
    {
        $terms = array_values($terms);
        [$matches] = $this->collectMatches($terms, $this->baseFilter(null));

        $scores = [];
        foreach ($this->scored($matches, count($terms), SearchMatch::ALL) as $dataset) {
            $scores[$dataset['id']] = [
                'distance' => $dataset['distance'],
                'containsWords' => $dataset['containsWords'],
            ];
        }

        return $scores;
    }

    /**
     * Matches as [datasetId => [termIndex => match[]]], plus each
     * dataset's title and publisher from whichever hit carried them first.
     *
     * @param  string[]  $terms
     * @return array{0: array, 1: array}
     */
    private function collectMatches(array $terms, string $baseFilter): array
    {
        $response = $terms === [] ? [] : $this->typesense->multiSearch(array_map(
            fn (string $term) => $this->termSearch($term, $baseFilter),
            $terms,
        ));

        $matches = [];
        $details = [];
        foreach ($response['results'] ?? [] as $termIndex => $result) {
            foreach ($result['grouped_hits'] ?? [] as $group) {
                $datasetId = (int) ($group['group_key'][0] ?? 0);
                foreach ($group['hits'] ?? [] as $hit) {
                    $documentMatch = $this->documentMatch($hit, $terms[$termIndex] ?? '');
                    if ($documentMatch === null) {
                        continue;
                    }
                    $matches[$datasetId][$termIndex][] = $documentMatch;
                    $details[$datasetId] ??= [
                        'title' => $hit['document']['datasetTitle'] ?? '',
                        'publisherName' => $hit['document']['publisherName'] ?? '',
                    ];
                }
            }
        }

        // Hybrid ranking interleaves the two kinds of hit; show word matches
        // first, then the closest by meaning.
        foreach ($matches as &$byTerm) {
            foreach ($byTerm as &$documentMatches) {
                usort($documentMatches, fn ($a, $b) => [$a['matchedBy'] !== 'words', $a['distance'] ?? 1.0]
                    <=> [$b['matchedBy'] !== 'words', $b['distance'] ?? 1.0]);
            }
        }
        unset($byTerm, $documentMatches);

        return [$matches, $details];
    }

    private function termSearch(string $term, string $filter): array
    {
        $threshold = (float) static::setting('distance_threshold', 0.70);
        $candidates = (int) static::setting('vector_candidates', 2000);

        return [
            'collection' => $this->indexCollection(),
            'q' => $term,
            'query_by' => $this->queryBy(),
            'exclude_fields' => $this->excludeFields(),
            'filter_by' => $filter,
            'vector_query' => "embedding:([], k: {$candidates}, distance_threshold: {$threshold})",
            // Not drop_tokens_threshold: 0 - with no keyword hits it empties
            // the vector hits too. Partial word matches are sifted in documentMatch().
            'prefix' => false,
            'num_typos' => (int) static::setting('num_typos', 1),
            // Gives keyword hits a vector distance too, for sifting and ordering.
            'rerank_hybrid_matches' => true,
            'group_by' => 'dataset_id',
            'group_limit' => (int) static::setting('per_dataset', 25),
            'per_page' => (int) static::setting('hits_per_term', 250),
        ];
    }

    private function baseFilter(?array $datasetIds): string
    {
        $readable = PartnerContext::readableContextsFor($this->partnerContext->getPartner());
        $clauses = ['partnerContext:=['.implode(',', array_map(
            fn (string $c) => '`'.str_replace('`', '', $c).'`',
            $readable,
        )).']'];

        if ($datasetIds !== null) {
            $clauses[] = 'dataset_id:=['.implode(',', array_map('intval', $datasetIds ?: [0])).']';
        }

        return implode(' && ', $clauses);
    }

    /**
     * A hit as a match, or null when it only shares some of the term's
     * words and isn't close in meaning ("measured at clinic" for
     * "depression measures").
     */
    private function documentMatch(array $hit, string $term): ?array
    {
        $doc = $hit['document'] ?? [];
        $distance = isset($hit['vector_distance']) ? (float) $hit['vector_distance'] : null;
        $wordCount = count(preg_split('/\s+/', trim($term), -1, PREG_SPLIT_NO_EMPTY));
        $allWords = (int) ($hit['text_match_info']['tokens_matched'] ?? 0) >= max(1, $wordCount);
        $close = $distance !== null
            && $distance <= (float) static::setting('distance_threshold', 0.70);

        if (! $allWords && ! $close) {
            return null;
        }

        return ['id' => $doc['id'] ?? null]
            + $this->matchFields($doc)
            + [
                'matchedBy' => $allWords ? 'words' : 'meaning',
                'distance' => $distance !== null ? round($distance, 3) : null,
            ];
    }

    /**
     * Dataset ids, best first: those matching more terms, then those whose
     * closest documents are closest overall.
     */
    private function rank(array $matches, int $termCount, SearchMatch $match): array
    {
        return array_column($this->scored($matches, $termCount, $match), 'id');
    }

    /**
     * The datasets kept, best first, each with its ranking key and how well
     * it matched (see matchingDatasetScores()). A missing distance ranks as
     * 1.0, after every meaning match, but is reported as null.
     */
    private function scored(array $matches, int $termCount, SearchMatch $match): array
    {
        $scored = [];
        foreach ($matches as $datasetId => $byTerm) {
            if ($match === SearchMatch::ALL && count($byTerm) < $termCount) {
                continue;
            }

            $rankDistance = 0.0;
            $termDistances = [];
            $containsWords = true;
            foreach ($byTerm as $documentMatches) {
                $rankDistance += min(array_map(fn ($v) => $v['distance'] ?? 1.0, $documentMatches));

                $known = array_filter(array_column($documentMatches, 'distance'), fn ($d) => $d !== null);
                if ($known !== []) {
                    $termDistances[] = min($known);
                }
                $containsWords = $containsWords
                    && in_array('words', array_column($documentMatches, 'matchedBy'), true);
            }

            $scored[] = [
                'id' => $datasetId,
                'terms' => count($byTerm),
                'rankDistance' => $rankDistance,
                // The weakest term decides; null only when no term has a distance.
                'distance' => $termDistances === [] ? null : max($termDistances),
                'containsWords' => $containsWords,
            ];
        }

        usort($scored, fn ($a, $b) => [$b['terms'], $a['rankDistance']] <=> [$a['terms'], $b['rankDistance']]);

        return $scored;
    }

    /**
     * Title and publisher for datasets without a matching document, from the
     * dataset index so the partner scope still applies.
     */
    private function datasetDetails(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $result = $this->typesense->rawSearch((new DatasetVersion())->searchableAs(), '*', [
            'filter_by' => $this->baseFilter($ids),
            'include_fields' => 'dataset_id,title,publisherName',
            'per_page' => count($ids),
        ]);

        $details = [];
        foreach ($result['hits'] ?? [] as $hit) {
            $doc = $hit['document'];
            $details[(int) $doc['dataset_id']] = [
                'title' => $doc['title'] ?? '',
                'publisherName' => $doc['publisherName'] ?? '',
            ];
        }

        return $details;
    }
}
