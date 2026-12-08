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

    protected function matchFields(array $document): array
    {
        return [
            'field' => $document['field'] ?? '',
            'text' => $document['text'] ?? '',
        ];
    }
}
