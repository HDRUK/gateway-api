<?php

namespace App\Jobs;

final readonly class SearchAnalyticsData
{
    public function __construct(
        public string $uuid,
        public string $entityType,
        public ?string $searchTerm,
        public array $filters,
        public string $dataSource,
        public array $entityIds,
        public int $entitiesReturned,
        /**
         * Semantic searches only: each result's similarity, in page order,
         * as [id, tier, distance]. Empty for keyword searches.
         *
         * @var array<int, array{id: int, tier: string, distance: float|null}>
         */
        public array $similarities = [],
    ) {
    }
}
