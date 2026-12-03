<?php

namespace App\Services\Search;

use App\Context\PartnerContext;
use App\Services\Search\SearchTraits\SearchesEmbeddedDocuments;
use App\Services\TypesenseService;

/**
 * Finds datasets by the variables they hold. Each term is matched against
 * every variable's name and description, by meaning (embedding distance)
 * and by its words; datasets are then kept when they match all terms, or
 * any of them.
 *
 * The search itself comes from SearchesEmbeddedDocuments.
 */
class VariableSearch
{
    use SearchesEmbeddedDocuments;

    public function __construct(
        private readonly TypesenseService $typesense,
        private readonly PartnerContext $partnerContext,
    ) {
    }

    public static function configKey(): string
    {
        return VariableIndex::configKey();
    }

    protected function indexCollection(): string
    {
        return VariableIndex::collectionName();
    }

    protected function queryBy(): string
    {
        return 'label,description,embedding';
    }

    protected function matchFields(array $document): array
    {
        return [
            'table' => $document['tableName'] ?? '',
            'name' => $document['name'] ?? '',
            'description' => $document['description'] ?? '',
            'dataType' => $document['dataType'] ?? '',
        ];
    }
}
