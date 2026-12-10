<?php

namespace Tests\Unit\Partners\Abpi;

use App\Partners\Abpi\AbpiExtension;
use App\Partners\PartnerExtensions;
use Tests\TestCase;

/**
 * What the ABPI directory adds to core: its search filters, the facts its
 * result cards show and the categories its dataset page shows.
 */
class AbpiExtensionTest extends TestCase
{
    private function metadata(): array
    {
        return json_decode(
            file_get_contents(base_path('tests/Unit/test_files/abpi/cohort_biobank.json')),
            true
        );
    }

    private function envelope(?array $metadata = null): array
    {
        return ['gwdmVersion' => '2.3', 'metadata' => $metadata ?? $this->metadata()];
    }

    public function test_is_the_extension_for_the_abpi_partner_context(): void
    {
        $this->assertInstanceOf(AbpiExtension::class, app(PartnerExtensions::class)->for('ABPI'));
    }

    public function test_adds_the_contract_filters_as_facet_fields(): void
    {
        $this->assertSame(
            ['abpiTherapeuticArea', 'abpiSampleType', 'abpiDataHeld', 'abpiDataLinkage', 'abpiIndustryAccess'],
            array_column(app(AbpiExtension::class)->searchFields(), 'name'),
        );
        foreach (app(AbpiExtension::class)->searchFields() as $field) {
            $this->assertTrue($field['facet']);
            $this->assertTrue($field['optional']);
        }
    }

    public function test_indexes_the_contract_filters_of_an_entry(): void
    {
        $values = app(AbpiExtension::class)->searchValues($this->envelope());

        $this->assertSame(['Cardiovascular', 'Metabolic & diabetes'], $values['abpiTherapeuticArea']);
        $this->assertSame(['Blood', 'DNA / RNA'], $values['abpiSampleType']);
        $this->assertSame(
            ['Questionnaires & lifestyle', 'Physical measurements', 'Biomarkers & lab tests'],
            $values['abpiDataHeld']
        );
        $this->assertSame('No', $values['abpiDataLinkage']);
        $this->assertSame('Yes', $values['abpiIndustryAccess']);
        foreach (['abpiFundingSourceType', 'abpiFollowUp', 'abpiEhrLink'] as $dropped) {
            $this->assertArrayNotHasKey($dropped, $values);
        }
    }

    public function test_indexes_missing_answers_as_null(): void
    {
        $metadata = $this->metadata();
        data_forget($metadata, 'abpi.consentAndAccess');
        data_forget($metadata, 'abpi.diseaseAreaSamplesAndData.sampleTypes');

        $values = app(AbpiExtension::class)->searchValues($this->envelope($metadata));

        $this->assertNull($values['abpiSampleType']);
        $this->assertNull($values['abpiIndustryAccess']);
        $this->assertNull($values['abpiDataLinkage']);
        $this->assertSame(['Cardiovascular', 'Metabolic & diabetes'], $values['abpiTherapeuticArea']);
    }

    public function test_refers_to_the_gateway_datasets_an_entry_is_also_on(): void
    {
        $metadata = $this->metadata();
        $metadata['linkage']['datasetLinkage']['linkedDatasets'] = [
            ['pid' => 'example-pid-1', 'title' => 'Example One'],
            ['title' => 'Example without a pid'],
        ];

        $this->assertSame(['example-pid-1'], app(AbpiExtension::class)->referencedDatasetPids($metadata));
    }

    public function test_card_facts_are_the_size_samples_and_resolved_gateway_links(): void
    {
        $metadata = $this->metadata();
        $metadata['linkage']['datasetLinkage']['linkedDatasets'] = [
            ['pid' => 'example-pid-1', 'title' => 'Example One', 'url' => 'http://elsewhere.example/en/dataset/9'],
            ['pid' => 'example-pid-2', 'title' => 'Example Two', 'url' => 'http://elsewhere.example/en/dataset/8'],
        ];

        $facts = app(AbpiExtension::class)->cardFacts($metadata, ['example-pid-1' => 23]);

        $this->assertSame([
            'size' => '~12,000 participants; ~40,000 serum and plasma aliquots',
            'sampleTypes' => 'Serum; plasma; whole blood (DNA)',
            'alsoOnGateway' => [['id' => 23, 'title' => 'Example One']],
        ], $facts);
    }

    public function test_dataset_extras_are_the_filter_categories(): void
    {
        $extras = app(AbpiExtension::class)->datasetExtras($this->envelope());

        $this->assertSame(['Cardiovascular', 'Metabolic & diabetes'], $extras['categories']['therapeuticArea']);
        $this->assertContains('Blood', $extras['categories']['sampleType']);
        $this->assertSame(['England'], $extras['categories']['nation']);
    }

    public function test_an_envelope_without_abpi_answers_has_no_extras(): void
    {
        $this->assertNull(app(AbpiExtension::class)->datasetExtras(['metadata' => ['summary' => []]]));
    }
}
