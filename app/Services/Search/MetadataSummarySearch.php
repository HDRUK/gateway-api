<?php

namespace App\Services\Search;

use App\Context\PartnerContext;
use App\Services\Search\SearchTraits\SearchesEmbeddedDocuments;
use App\Services\TypesenseService;

/**
 * Finds datasets by their summary metadata. The search itself
 * comes from SearchesEmbeddedDocuments.
 */
class MetadataSummarySearch
{
    use SearchesEmbeddedDocuments;

    public function __construct(
        private readonly TypesenseService $typesense,
        private readonly PartnerContext $partnerContext,
    ) {
    }

    public static function configKey(): string
    {
        return MetadataSummaryIndex::configKey();
    }

    protected function indexCollection(): string
    {
        return MetadataSummaryIndex::collectionName();
    }

    /**
     * Summary text, then publisher and structural metadata by words only, then meaning.
     */
    protected function queryBy(): string
    {
        return 'text,publisherName,structuralTableNames,structuralColumnNames,structuralColumnDescriptions,embedding';
    }

    /** The structural lists are only matched on. */
    protected function excludeFields(): string
    {
        return 'embedding,structuralTableNames,structuralColumnNames,structuralColumnDescriptions';
    }

    /**
     * matchingDatasetScores() with a tier for display, best first:
     *   exact   matched only by words that came back without a distance
     *   strong  distance up to similarity_tiers.strong
     *   good    up to similarity_tiers.good
     *   weak    up to the cut-off (distance_threshold)
     * The tiers depend on the model and cut-off: revisit them if either changes.
     *
     * @param  string[]  $terms
     * @return array<int, array{tier: string, distance: float|null, containsWords: bool}>
     */
    public function matchingSimilarities(array $terms): array
    {
        $tiers = (array) static::setting('similarity_tiers', []);
        $strong = (float) ($tiers['strong'] ?? 0.13);
        $good = (float) ($tiers['good'] ?? 0.16);

        return array_map(fn (array $score) => [
            'tier' => match (true) {
                $score['distance'] === null => 'exact',
                $score['distance'] <= $strong => 'strong',
                $score['distance'] <= $good => 'good',
                default => 'weak',
            },
        ] + $score, $this->matchingDatasetScores($terms));
    }

    protected function matchFields(array $document): array
    {
        return [
            'field' => $document['field'] ?? '',
            'text' => $document['text'] ?? '',
        ];
    }
}
