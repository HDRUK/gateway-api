<?php

namespace App\Services\Gwdm;

use App\Services\Abpi\AbpiFacetClassifier;

/**
 * GWDM 2.3 adds population and waveOf (no behaviour change), and
 * required.recordType, so a GWDM record is no longer always a dataset:
 * "caseStudy" records (CROCOD trial case studies) are stored the same way but
 * must stay out of dataset search. "cohortBiobank" records (ABPI directory
 * entries) are datasets, and index their abpi answers for the ABPI filters.
 */
class Gwdm23Handler extends Gwdm2xHandler
{
    public const RECORD_TYPE_DATASET = 'dataset';
    public const RECORD_TYPE_CASE_STUDY = 'caseStudy';
    public const RECORD_TYPE_COHORT_BIOBANK = 'cohortBiobank';

    public function hasRecordTypes(): bool
    {
        return true;
    }

    /**
     * Adds the GWDM 2.3 population section's categorical fields, which
     * advanced search filters on, and the ABPI BioBanks filters the ABPI
     * contract asks for: therapeutic area, sample type and data held (free
     * text sorted into categories by AbpiFacetClassifier), data linkage and
     * commercial eligibility. Yes/No/Uncertain answers are indexed as
     * strings, since "Uncertain" is neither true nor false.
     */
    public function toSearchableFields(array $envelope): array
    {
        $population = data_get($envelope, 'metadata.population', []) ?? [];
        $abpi = data_get($envelope, 'metadata.abpi', []) ?? [];

        return array_merge(parent::toSearchableFields($envelope), [
            'waveType' => $this->nonEmptyString(data_get($population, 'wave.waveType')),
            'recruitmentStatus' => $this->nonEmptyString(data_get($population, 'recruitment.status')),
            'followUpFrequency' => $this->nonEmptyString(data_get($population, 'followUpSchedule.frequency')),
            'isLongitudinal' => $this->booleanOrNull(data_get($population, 'studyDesign.isLongitudinal')),
            'isFamilyBased' => $this->booleanOrNull(data_get($population, 'studyDesign.isFamilyBased')),
            'abpiTherapeuticArea' => $this->abpiCategories($abpi, 'therapeuticArea'),
            'abpiSampleType' => $this->abpiCategories($abpi, 'sampleType'),
            'abpiDataHeld' => $this->abpiCategories($abpi, 'dataHeld'),
            'abpiDataLinkage' => $this->nonEmptyString(data_get($abpi, 'consentAndAccess.dataLinkage.answer')),
            'abpiIndustryAccess' => $this->nonEmptyString(data_get($abpi, 'consentAndAccess.industryAccessibility.answer')),
        ]);
    }

    public function isDatasetRecord(array $envelope): bool
    {
        return data_get($envelope, 'metadata.required.recordType', self::RECORD_TYPE_DATASET)
            !== self::RECORD_TYPE_CASE_STUDY;
    }

    /**
     * @return string[]|null
     */
    private function abpiCategories(array $abpi, string $facet): ?array
    {
        $classifier = app(AbpiFacetClassifier::class);
        $text = data_get($abpi, $classifier->path($facet));

        return $classifier->classify($facet, is_string($text) ? $text : null);
    }

    // Unknown stays unknown: only a stated true or false is indexed.
    private function booleanOrNull(mixed $value): ?bool
    {
        return is_bool($value) ? $value : null;
    }
}
