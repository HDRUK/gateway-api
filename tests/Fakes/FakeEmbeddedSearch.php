<?php

namespace Tests\Fakes;

use App\Context\PartnerContext;
use App\Services\Search\SearchTraits\SearchesEmbeddedDocuments;
use App\Services\TypesenseService;

/** Test search using SearchesEmbeddedDocuments, over FakeEmbeddedIndex. */
class FakeEmbeddedSearch
{
    use SearchesEmbeddedDocuments;

    public function __construct(
        private readonly TypesenseService $typesense,
        private readonly PartnerContext $partnerContext,
    ) {
    }

    public static function configKey(): string
    {
        return FakeEmbeddedIndex::configKey();
    }

    protected function indexCollection(): string
    {
        return FakeEmbeddedIndex::collectionName();
    }

    protected function queryBy(): string
    {
        return 'text,embedding';
    }

    protected function matchFields(array $document): array
    {
        return ['name' => $document['name'] ?? ''];
    }
}
