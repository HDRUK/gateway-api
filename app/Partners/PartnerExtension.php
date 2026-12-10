<?php

namespace App\Partners;

/**
 * What a partner adds to core dataset behaviour. Core code finds a record's
 * extension by its partner context (PartnerExtensions) and never names a
 * partner itself; a partner without an extension behaves as any dataset.
 *
 * Extend BasePartnerExtension and override only what the partner needs, then
 * register it in config/partners.php under `extensions`.
 */
interface PartnerExtension
{
    /**
     * Typesense field definitions the partner adds to the dataset collection.
     * Fields marked `facet` are also faceted and filterable in search.
     *
     * @return array<int, array<string, mixed>>
     */
    public function searchFields(): array;

    /**
     * The record's values for those fields.
     *
     * @param  array<string, mixed>  $envelope  {gwdmVersion, metadata}
     * @return array<string, mixed>
     */
    public function searchValues(array $envelope): array;

    /**
     * pids of the Gateway datasets the record refers to. Core resolves them
     * to active dataset ids, for every result at once, before cardFacts.
     *
     * @param  array<string, mixed>  $metadata
     * @return string[]
     */
    public function referencedDatasetPids(array $metadata): array;

    /**
     * Facts for the record's search result card, sent as
     * `additional.partner.facts`; null for none.
     *
     * @param  array<string, mixed>  $metadata
     * @param  array<string, int>  $datasetIdsByPid  active datasets the record refers to
     * @return array<string, mixed>|null
     */
    public function cardFacts(array $metadata, array $datasetIdsByPid): ?array;

    /**
     * Extras for the dataset page, sent as `partner_extras`; null for none.
     *
     * @param  array<string, mixed>  $envelope  {gwdmVersion, metadata}
     * @return array<string, mixed>|null
     */
    public function datasetExtras(array $envelope): ?array;
}
