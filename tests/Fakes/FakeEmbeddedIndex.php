<?php

namespace Tests\Fakes;

use App\Contracts\EmbeddedDocumentIndex;
use App\Models\DatasetVersion;
use App\Services\Search\SearchTraits\IndexesEmbeddedDocuments;
use App\Services\TypesenseService;

/**
 * Test index using IndexesEmbeddedDocuments, so the trait's
 * behaviour is tested once rather than through every real index.
 */
class FakeEmbeddedIndex implements EmbeddedDocumentIndex
{
    use IndexesEmbeddedDocuments;

    public array $documents = [];

    public function __construct(private readonly TypesenseService $typesense)
    {
    }

    public static function configKey(): string
    {
        return 'typesense.fake_index';
    }

    public static function documentNoun(): string
    {
        return 'widgets';
    }

    protected static function defaultCollectionName(): string
    {
        return 'fake_index';
    }

    public function schema(): array
    {
        return ['name' => self::collectionName(), 'fields' => []];
    }

    public function documentsFor(DatasetVersion $version): array
    {
        return $this->documents;
    }
}
