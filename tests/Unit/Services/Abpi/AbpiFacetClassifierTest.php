<?php

namespace Tests\Unit\Services\Abpi;

use App\Services\Abpi\AbpiFacetClassifier;
use Tests\TestCase;

/**
 * Sorts ABPI's free-text answers into the filter categories the contract asks
 * for. Phrases here are fictional, written to exercise the rules.
 */
class AbpiFacetClassifierTest extends TestCase
{
    private function classify(string $facet, ?string $text): ?array
    {
        return app(AbpiFacetClassifier::class)->classify($facet, $text);
    }

    public function test_a_record_can_fall_in_several_categories(): void
    {
        $this->assertSame(
            ['Oncology', 'Haematology', 'Rare disease'],
            $this->classify('therapeuticArea', 'Haematology / haemato-oncology; rare diseases')
        );
    }

    public function test_text_matching_no_category_is_other(): void
    {
        $this->assertSame(['Other'], $this->classify('therapeuticArea', 'Early detection and treatment'));
    }

    public function test_no_text_means_no_categories(): void
    {
        $this->assertNull($this->classify('sampleType', null));
        $this->assertNull($this->classify('sampleType', '  '));
    }

    public function test_blood_pressure_is_not_a_blood_sample(): void
    {
        $this->assertSame(['Urine'], $this->classify('sampleType', 'Urine; blood pressure taken at each visit'));
    }

    public function test_metabolomics_is_not_metabolic_disease(): void
    {
        $this->assertNotContains(
            'Metabolic & diabetes',
            $this->classify('therapeuticArea', 'Metabolomics; multi-omic epidemiology')
        );
    }

    public function test_tissue_covers_ffpe_and_frozen_biopsies(): void
    {
        $this->assertSame(
            ['Tissue (FFPE / frozen)'],
            $this->classify('sampleType', 'FFPE blocks and fresh-frozen biopsies')
        );
    }

    public function test_data_held_categories(): void
    {
        $this->assertSame(
            ['Linked health records', 'Imaging', 'Genomic & omics'],
            $this->classify('dataHeld', 'Linked HES records; MRI imaging; whole genome sequencing')
        );
    }

    public function test_an_unknown_facet_is_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->classify('consentModel', 'Broad consent');
    }

    public function test_nation_names_the_uk_nations_a_location_is_in(): void
    {
        $this->assertSame(['England'], $this->classify('nation', 'Inner London (10 boroughs); 51 secondary schools'));
        $this->assertSame(['Scotland', 'Wales'], $this->classify('nation', 'Glasgow and Cardiff'));
        $this->assertSame(['Northern Ireland'], $this->classify('nation', 'Belfast'));
        $this->assertSame(['UK-wide'], $this->classify('nation', 'UK-wide, 22 assessment centres'));
    }

    public function test_categories_for_a_record_gathers_every_facet(): void
    {
        $categories = app(AbpiFacetClassifier::class)->categoriesFor([
            'identification' => ['geographicLocation' => 'Manchester, England, UK'],
            'diseaseAreaSamplesAndData' => [
                'therapeuticArea' => 'Cardiovascular; mental health',
                'sampleTypes' => 'Serum; saliva',
                'clinicalDataTypes' => null,
            ],
        ]);

        $this->assertSame([
            'therapeuticArea' => ['Cardiovascular', 'Mental health'],
            'sampleType' => ['Blood', 'Saliva & swabs'],
            'dataHeld' => null,
            // A named nation is more useful than "UK-wide" from a trailing "UK".
            'nation' => ['England'],
        ], $categories);
    }

    public function test_a_record_without_abpi_answers_has_no_categories(): void
    {
        $this->assertNull(app(AbpiFacetClassifier::class)->categoriesFor([]));
    }

    /**
     * Patterns match anywhere in the text unless anchored, so a short stem
     * can match inside an unrelated word.
     */
    public function test_dental_is_not_found_inside_other_words(): void
    {
        $this->assertSame(
            ['Respiratory'],
            $this->classify('therapeuticArea', 'Respiratory health in university students; incident asthma')
        );
        $this->assertSame(
            ['Dental & oral health'],
            $this->classify('therapeuticArea', 'Dentistry; dental caries')
        );
    }

    public function test_named_diseases_are_not_pan_disease(): void
    {
        $this->assertNotContains('Pan-disease', $this->classify('therapeuticArea', 'Multiple sclerosis'));
        $this->assertNotContains('Pan-disease', $this->classify('therapeuticArea', 'Multiple myeloma'));
        $this->assertNotContains('Pan-disease', $this->classify('therapeuticArea', 'Systemic lupus erythematosus'));
        $this->assertNotContains('Pan-disease', $this->classify('therapeuticArea', 'Systemic sclerosis'));
        $this->assertContains('Pan-disease', $this->classify('therapeuticArea', 'Multiple long-term conditions'));
        $this->assertContains('Pan-disease', $this->classify('therapeuticArea', 'Systemic inflammation across diseases'));
    }

    public function test_mental_health_is_not_found_inside_other_words(): void
    {
        $this->assertSame(['Other'], $this->classify('dataHeld', 'Environmental exposures'));
        $this->assertNotContains(
            'Cognitive & mental health',
            $this->classify('dataHeld', 'Experimental assay results')
        );
        $this->assertContains('Cognitive & mental health', $this->classify('dataHeld', 'Mental wellbeing scores'));
    }
}
