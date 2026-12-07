<?php

namespace App\Partners\Abpi;

use InvalidArgumentException;

/**
 * Converts one row of the ABPI cohort and biobank survey spreadsheet (RAND
 * Europe for ABPI, "Cohort & Biobank Mapping" sheet) into an ABPI 1.0.0
 * record, which TRASER then translates to GWDM 2.3.
 *
 * Rules:
 *  - A cell that only says "Not applicable" or "Information not available"
 *    (any case, optional full stop) is left out and listed in missingValues
 *    as "not applicable" / "not provided". The same words inside longer text
 *    are kept, as are "[Inferred: ...]" tags and "Uncertain".
 *  - A blank cell is left out with no reason recorded.
 *  - Contacts keep only the email addresses in the cell.
 *  - Yes/No/Uncertain columns: answer is the cell's leading word, detail is
 *    the whole cell. A cell that doesn't lead with one keeps only the detail.
 *  - Funding source type is split on ";", each value one of FUNDING_TYPES.
 *  - Links are split on "|" or line breaks; an optional "Label:" prefix
 *    becomes the title, otherwise the title is the address itself. A bare
 *    "www." address gets https://, and spaces typed into an address are
 *    encoded as %20.
 *  - "Clinical and supplementary data" is one column from the 2026-12-04
 *    survey (v3) on. Earlier surveys split it into "Type(s) of clinical data"
 *    and "Supplementary data available"; those spreadsheets are rejected for
 *    the missing column rather than half-imported.
 */
class AbpiSurveyConverter
{
    public const SCHEMA_VERSION = '1.0.0';

    public const FUNDING_TYPES = ['Public', 'Charity', 'Private', 'Uncertain'];

    private const ANSWERS = ['Yes', 'No', 'Uncertain'];

    private const MISSING = [
        'not applicable' => 'not applicable',
        'information not available' => 'not provided',
    ];

    /** Spreadsheet column header => [ABPI path, kind]. */
    public const COLUMNS = [
        'Name of resource' => ['identification.name', 'text'],
        'Resource contact' => ['identification.contactPoints', 'emails'],
        'Acronym or short name' => ['identification.acronym', 'text'],
        'Current participating institutions' => ['identification.participatingInstitutions', 'text'],
        'Lead organisation / host institution' => ['identification.leadOrganisation', 'text'],
        'Geographic location' => ['identification.geographicLocation', 'text'],
        'Number of patients and/or samples' => ['identification.size', 'text'],
        'Patient follow-up / recall?' => ['identification.followUp', 'answer'],
        'EHR link (Yes/No/Uncertain)' => ['identification.ehrLink', 'answer'],
        'Other (identification)' => ['identification.other', 'text'],
        'Funding source type' => ['fundingAndGovernance.fundingSourceType', 'fundingTypes'],
        'Current funding source(s)' => ['fundingAndGovernance.currentFunders', 'text'],
        'Funding timeline' => ['fundingAndGovernance.fundingTimeline', 'text'],
        'Governance / management for samples' => ['fundingAndGovernance.sampleGovernance', 'text'],
        'Therapeutic area' => ['diseaseAreaSamplesAndData.therapeuticArea', 'text'],
        'Therapeutic area focus' => ['diseaseAreaSamplesAndData.therapeuticAreaFocus', 'text'],
        'Type(s) of biological sample collected' => ['diseaseAreaSamplesAndData.sampleTypes', 'text'],
        'Clinical and supplementary data' => ['diseaseAreaSamplesAndData.clinicalDataTypes', 'text'],
        'Other (samples and data)' => ['diseaseAreaSamplesAndData.other', 'text'],
        'Consent model' => ['consentAndAccess.consentModel', 'text'],
        'Access model' => ['consentAndAccess.accessModel', 'text'],
        'Pharmaceutical industry accessibility' => ['consentAndAccess.industryAccessibility', 'answer'],
        'Data linkage (Yes/No/Uncertain)' => ['consentAndAccess.dataLinkage', 'answer'],
        'Types of data linkage' => ['consentAndAccess.dataLinkageTypes', 'text'],
        'Other (consent and access)' => ['consentAndAccess.other', 'text'],
        'Notes' => ['notes', 'text'],
        'Links' => ['links', 'links'],
    ];

    /**
     * @param  array<string, mixed>  $row  column header => cell value
     */
    public function convert(array $row, string $pid, string $timestamp): array
    {
        $record = [
            'pid' => $pid,
            'version' => self::SCHEMA_VERSION,
            'issued' => $timestamp,
            'modified' => $timestamp,
        ];
        $missing = [];

        foreach (self::COLUMNS as $header => [$path, $kind]) {
            if (!array_key_exists($header, $row)) {
                throw new InvalidArgumentException("Column \"{$header}\" is missing from the spreadsheet");
            }

            $cell = trim((string) $row[$header]);
            if ($cell === '') {
                continue;
            }

            $reason = self::MISSING[strtolower(rtrim($cell, '.'))] ?? null;
            if ($reason !== null) {
                $missing[] = ['field' => $path, 'reason' => $reason];
                continue;
            }

            $value = match ($kind) {
                'text' => $cell,
                'emails' => $this->emails($cell),
                'answer' => $this->answer($cell),
                'fundingTypes' => $this->fundingTypes($cell),
                'links' => $this->links($cell),
            };

            if ($value !== null && $value !== []) {
                data_set($record, $path, $value);
            }
        }

        if (!isset($record['identification']['name'])) {
            throw new InvalidArgumentException('Row has no "Name of resource"');
        }

        if ($missing !== []) {
            $record['missingValues'] = $missing;
        }

        return $record;
    }

    /** @return string[] */
    private function emails(string $cell): array
    {
        preg_match_all('/[^\s@(),;<>]+@[^\s@(),;<>]+\.[A-Za-z]{2,}/', $cell, $matches);

        return array_values(array_unique($matches[0]));
    }

    private function answer(string $cell): array
    {
        $lead = ucfirst(strtolower(preg_split('/[^A-Za-z]/', $cell, 2)[0]));

        return in_array($lead, self::ANSWERS, true)
            ? ['answer' => $lead, 'detail' => $cell]
            : ['detail' => $cell];
    }

    /** @return string[] */
    private function fundingTypes(string $cell): array
    {
        $types = [];
        foreach (array_filter(array_map('trim', explode(';', $cell))) as $value) {
            $type = ucfirst(strtolower($value));
            if (!in_array($type, self::FUNDING_TYPES, true)) {
                throw new InvalidArgumentException(
                    "Unknown funding source type \"{$value}\"; expected one of " . implode(', ', self::FUNDING_TYPES)
                );
            }
            $types[] = $type;
        }

        return array_values(array_unique($types));
    }

    /** @return array<int, array{title: string, url: string}> */
    private function links(string $cell): array
    {
        $links = [];
        foreach (array_filter(array_map('trim', preg_split('/\||\R/', $cell))) as $part) {
            if (preg_match('/^(.+?):\s*((?:https?:\/\/|www\.).+)$/i', $part, $m)) {
                [$title, $url] = [trim($m[1]), $this->url($m[2])];
            } elseif (preg_match('/^(?:https?:\/\/|www\.)\S/i', $part)) {
                [$title, $url] = [$part, $this->url($part)];
            } else {
                throw new InvalidArgumentException("Link \"{$part}\" is not a web address");
            }
            $links[] = ['title' => $title, 'url' => $url];
        }

        return $links;
    }

    /** Adds https:// to a bare www. address and encodes spaces typed into it. */
    private function url(string $address): string
    {
        $address = trim($address);
        if (stripos($address, 'www.') === 0) {
            $address = 'https://' . $address;
        }

        return str_replace(' ', '%20', $address);
    }
}
