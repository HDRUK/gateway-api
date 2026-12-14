<?php

namespace Tests\Unit\Partners\Abpi;

use App\Partners\Abpi\AbpiSurveyConverter;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/**
 * Converts one row of the ABPI cohort and biobank survey spreadsheet into an
 * ABPI 1.0.0 record. All rows here are fictional: the real survey data is
 * confidential and embargoed, and must never be copied into the repo.
 */
class AbpiSurveyConverterTest extends TestCase
{
    /** A fictional row that converts to the schemata ABPI example. */
    private function exampleRow(): array
    {
        return [
            'Name of resource' => 'Example Regional Cardiometabolic Biobank',
            'Resource contact' => 'biobank@example.com or access.team@example.org',
            'Acronym or short name' => 'ERCB',
            'Current participating institutions' => 'Example University; Example NHS Foundation Trust',
            'Lead organisation / host institution' => 'Example University',
            'Geographic location' => 'North West England',
            'Number of patients and/or samples' => '~12,000 participants; ~40,000 serum and plasma aliquots',
            'Patient follow-up / recall?' => 'Yes – participants consented to recall for future studies.',
            'EHR link (Yes/No/Uncertain)' => 'Uncertain – public sources mention linkage to hospital records but do not confirm it.',
            'Other (identification)' => 'Recruitment ongoing since 2015.',
            'Funding source type' => 'Public; Charity',
            'Current funding source(s)' => 'Example Research Council (core funding, 2015-2030); Example Heart Charity (sample storage and processing).',
            'Funding timeline' => 'Funded 2015–2030.',
            'Governance / management for samples' => 'Example Biobank Steering Committee; HTA-licensed tissue bank.',
            'Therapeutic area' => 'Cardiovascular; metabolic',
            'Therapeutic area focus' => 'Type 2 diabetes, coronary heart disease and heart failure.',
            'Type(s) of biological sample collected' => 'Serum; plasma; whole blood (DNA)',
            'Clinical and supplementary data' => 'Baseline questionnaire; anthropometry; blood biochemistry',
            'Other (samples and data)' => 'Information not available',
            'Consent model' => 'Broad consent for future health research. [Inferred: from participant information sheet]',
            'Access model' => 'Application to the access committee; cost-recovery charges apply.',
            'Pharmaceutical industry accessibility' => 'Yes – commercial applicants accepted through the standard access route.',
            'Data linkage (Yes/No/Uncertain)' => 'No',
            'Types of data linkage' => 'Not applicable.',
            'Other (consent and access)' => 'not applicable',
            'Notes' => 'Fictional record for schema illustration only.',
            'Links' => 'Biobank website: https://biobank.example.com/ | https://directory.example.org/biobank/ercb',
        ];
    }

    private function convert(array $row): array
    {
        return (new AbpiSurveyConverter())->convert($row, 'pid-1', '2026-11-09T00:00:00.000Z');
    }

    public function test_converts_a_row_to_the_schemata_abpi_example(): void
    {
        $expected = json_decode(file_get_contents(__DIR__ . '/../../test_files/abpi/abpi_example.json'), true);
        unset($expected['id']);
        $expected['pid'] = 'pid-1';

        $this->assertEquals($expected, $this->convert($this->exampleRow()));
    }

    public function test_cells_that_only_say_missing_are_left_out_and_listed(): void
    {
        $record = $this->convert($this->exampleRow());

        $this->assertArrayNotHasKey('other', $record['diseaseAreaSamplesAndData']);
        $this->assertContains(
            ['field' => 'diseaseAreaSamplesAndData.other', 'reason' => 'not provided'],
            $record['missingValues']
        );
        $this->assertContains(
            ['field' => 'consentAndAccess.other', 'reason' => 'not applicable'],
            $record['missingValues']
        );
    }

    public function test_missing_text_inside_a_longer_answer_is_kept(): void
    {
        $row = $this->exampleRow();
        $row['Funding timeline'] = 'Funded to 2030; later funding: information not available.';

        $this->assertSame(
            'Funded to 2030; later funding: information not available.',
            $this->convert($row)['fundingAndGovernance']['fundingTimeline']
        );
    }

    public function test_a_blank_cell_is_left_out_without_a_reason(): void
    {
        $row = $this->exampleRow();
        $row['Notes'] = '   ';

        $record = $this->convert($row);

        $this->assertArrayNotHasKey('notes', $record);
        $this->assertNotContains('notes', array_column($record['missingValues'], 'field'));
    }

    public function test_an_answer_without_a_yes_no_or_uncertain_lead_keeps_only_the_detail(): void
    {
        $row = $this->exampleRow();
        $row['EHR link (Yes/No/Uncertain)'] = 'Partially, via regional records';

        $this->assertSame(
            ['detail' => 'Partially, via regional records'],
            $this->convert($row)['identification']['ehrLink']
        );
    }

    public function test_answer_leads_are_matched_regardless_of_case_and_punctuation(): void
    {
        $row = $this->exampleRow();
        $row['Data linkage (Yes/No/Uncertain)'] = 'yes, to HES';

        $this->assertSame('Yes', $this->convert($row)['consentAndAccess']['dataLinkage']['answer']);
    }

    public function test_contacts_keep_only_email_addresses(): void
    {
        $row = $this->exampleRow();
        $row['Resource contact'] = 'General enquiries (info@example.com); access via access@example.org.';

        $this->assertSame(
            ['info@example.com', 'access@example.org'],
            $this->convert($row)['identification']['contactPoints']
        );
    }

    public function test_an_unknown_funding_source_type_is_rejected(): void
    {
        $row = $this->exampleRow();
        $row['Funding source type'] = 'Public; Lottery';

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Lottery');
        $this->convert($row);
    }

    public function test_a_row_without_a_name_is_rejected(): void
    {
        $row = $this->exampleRow();
        $row['Name of resource'] = '';

        $this->expectException(InvalidArgumentException::class);
        $this->convert($row);
    }

    public function test_a_missing_column_is_rejected_so_a_changed_spreadsheet_is_noticed(): void
    {
        $row = $this->exampleRow();
        unset($row['Links']);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Links');
        $this->convert($row);
    }

    public function test_a_spreadsheet_with_the_old_separate_clinical_and_supplementary_columns_is_rejected(): void
    {
        $row = $this->exampleRow();
        unset($row['Clinical and supplementary data']);
        $row['Type(s) of clinical data'] = 'Baseline questionnaire';
        $row['Supplementary data available'] = 'Genotyping';

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Clinical and supplementary data');
        $this->convert($row);
    }

    public function test_clinical_and_supplementary_data_is_one_field(): void
    {
        $row = $this->exampleRow();
        $row['Clinical and supplementary data'] = 'Questionnaires; blood biochemistry; genome-wide genotyping';

        $area = $this->convert($row)['diseaseAreaSamplesAndData'];

        $this->assertSame('Questionnaires; blood biochemistry; genome-wide genotyping', $area['clinicalDataTypes']);
        $this->assertArrayNotHasKey('supplementaryData', $area);
    }

    public function test_a_link_that_is_not_a_web_address_is_rejected(): void
    {
        $row = $this->exampleRow();
        $row['Links'] = 'https://biobank.example.com/ | See the annual report';

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('See the annual report');
        $this->convert($row);
    }

    public function test_links_on_separate_lines_are_split_like_pipes(): void
    {
        $row = $this->exampleRow();
        $row['Links'] = "Directory: https://directory.example.org/1\nPaper (2015): https://journal.example.org/2";

        $this->assertSame([
            ['title' => 'Directory', 'url' => 'https://directory.example.org/1'],
            ['title' => 'Paper (2015)', 'url' => 'https://journal.example.org/2'],
        ], $this->convert($row)['links']);
    }

    public function test_spaces_inside_a_link_are_encoded(): void
    {
        $row = $this->exampleRow();
        $row['Links'] = 'Journal: https://journal.example.org/article/S0000-0000 (22)00000-0/fulltext';

        $this->assertSame(
            'https://journal.example.org/article/S0000-0000%20(22)00000-0/fulltext',
            $this->convert($row)['links'][0]['url']
        );
    }

    public function test_a_bare_www_address_gets_https(): void
    {
        $row = $this->exampleRow();
        $row['Links'] = 'www.example-cohort.org';

        $this->assertSame(
            [['title' => 'www.example-cohort.org', 'url' => 'https://www.example-cohort.org']],
            $this->convert($row)['links']
        );
    }
}
