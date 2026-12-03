<?php

namespace App\Partners\Abpi;

use App\Partners\BasePartnerExtension;
use Illuminate\Support\Arr;

/**
 * What the ABPI cohorts and biobanks directory adds to core: the filters its
 * contract asks for, its result cards' facts and its dataset page's filter
 * categories. Entries are GWDM 2.3 cohortBiobank records with their survey
 * answers under `abpi`.
 */
class AbpiExtension extends BasePartnerExtension
{
    public function __construct(private readonly AbpiFacetClassifier $classifier)
    {
    }

    /**
     * Therapeutic area, sample type and data held (free text sorted into
     * categories by AbpiFacetClassifier), data linkage and commercial
     * eligibility. Yes/No/Uncertain answers are strings, since "Uncertain"
     * is neither true nor false.
     */
    public function searchFields(): array
    {
        return [
            ['name' => 'abpiTherapeuticArea', 'type' => 'string[]', 'facet' => true, 'optional' => true],
            ['name' => 'abpiSampleType',      'type' => 'string[]', 'facet' => true, 'optional' => true],
            ['name' => 'abpiDataHeld',        'type' => 'string[]', 'facet' => true, 'optional' => true],
            ['name' => 'abpiDataLinkage',     'type' => 'string',   'facet' => true, 'optional' => true],
            ['name' => 'abpiIndustryAccess',  'type' => 'string',   'facet' => true, 'optional' => true],
        ];
    }

    public function searchValues(array $envelope): array
    {
        $abpi = data_get($envelope, 'metadata.abpi', []) ?? [];

        return [
            'abpiTherapeuticArea' => $this->categories($abpi, 'therapeuticArea'),
            'abpiSampleType' => $this->categories($abpi, 'sampleType'),
            'abpiDataHeld' => $this->categories($abpi, 'dataHeld'),
            'abpiDataLinkage' => $this->answer($abpi, 'consentAndAccess.dataLinkage.answer'),
            'abpiIndustryAccess' => $this->answer($abpi, 'consentAndAccess.industryAccessibility.answer'),
        ];
    }

    /**
     * The existing Gateway datasets the entry describes ("also on the
     * Gateway"), stored by the importer as dataset linkage.
     */
    public function referencedDatasetPids(array $metadata): array
    {
        return array_values(array_filter(array_map(
            fn ($link) => is_array($link) ? ($link['pid'] ?? null) : null,
            $this->linkedDatasets($metadata),
        )));
    }

    /**
     * The survey's size and sample types, and the active Gateway datasets the
     * entry is also on - by id, not the stored url, which carries the host of
     * the site that imported it.
     */
    public function cardFacts(array $metadata, array $datasetIdsByPid): ?array
    {
        $alsoOnGateway = [];
        foreach ($this->linkedDatasets($metadata) as $link) {
            $id = $datasetIdsByPid[$link['pid'] ?? ''] ?? null;
            if ($id !== null) {
                $alsoOnGateway[] = ['id' => (int) $id, 'title' => $link['title'] ?? null];
            }
        }

        return [
            'size' => Arr::get($metadata, 'abpi.identification.size'),
            'sampleTypes' => Arr::get($metadata, 'abpi.diseaseAreaSamplesAndData.sampleTypes'),
            'alsoOnGateway' => $alsoOnGateway,
        ];
    }

    /**
     * The entry's answers sorted into the directory's filter categories, for
     * the dataset page to show as chips.
     */
    public function datasetExtras(array $envelope): ?array
    {
        $abpi = data_get($envelope, 'metadata.abpi');
        $categories = is_array($abpi) ? $this->classifier->categoriesFor($abpi) : null;

        return $categories === null ? null : ['categories' => $categories];
    }

    /**
     * @return string[]|null
     */
    private function categories(array $abpi, string $facet): ?array
    {
        $text = data_get($abpi, $this->classifier->path($facet));

        return $this->classifier->classify($facet, is_string($text) ? $text : null);
    }

    private function answer(array $abpi, string $path): ?string
    {
        $value = data_get($abpi, $path);

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    /**
     * @return array<int, mixed>
     */
    private function linkedDatasets(array $metadata): array
    {
        $links = Arr::get($metadata, 'linkage.datasetLinkage.linkedDatasets');

        return is_array($links) ? $links : [];
    }
}
