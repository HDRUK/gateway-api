<?php

namespace App\Services\Comparison;

use App\Services\Search\VariableIndex;
use App\Services\TypesenseService;
use Psr\Log\LoggerInterface;

/**
 * Whether the variables comparison gets a second opinion from the search
 * index's embeddings, and from where. Off when the index is disabled (the
 * scout driver isn't Typesense, as in tests and environments without it) or
 * when comparison.variables.embedding_min is 0.
 */
class VariableAffinityFactory
{
    public function __construct(
        private readonly TypesenseService $typesense,
        private readonly LoggerInterface $logger,
    ) {
    }

    /** Below this similarity of embeddings, a link found by words alone is dropped. */
    public function minimum(): float
    {
        return (float) config('comparison.variables.embedding_min');
    }

    /**
     * @param  array<int, array<int, string>>  $ids  the index document id of each variable, by dataset then position
     */
    public function make(array $ids): ?VariableAffinity
    {
        if ($this->minimum() <= 0 || ! VariableIndex::enabled()) {
            return null;
        }

        return new TypesenseVariableAffinity($this->typesense, VariableIndex::collectionName(), $ids, $this->logger);
    }
}
