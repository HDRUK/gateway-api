<?php

namespace App\Partners;

/**
 * A partner extension that adds nothing; override only what a partner needs.
 */
abstract class BasePartnerExtension implements PartnerExtension
{
    public function searchFields(): array
    {
        return [];
    }

    public function searchValues(array $envelope): array
    {
        return [];
    }

    public function referencedDatasetPids(array $metadata): array
    {
        return [];
    }

    public function cardFacts(array $metadata, array $datasetIdsByPid): ?array
    {
        return null;
    }

    public function datasetExtras(array $envelope): ?array
    {
        return null;
    }
}
