<?php

namespace Tests\Feature\V2;

use App\Models\Dataset;
use App\Models\DatasetVersion;
use App\Models\Team;
use Tests\TestCase;
use Tests\Traits\MockExternalApis;

/**
 * A dataset comes with whatever its partner's extension adds for the dataset
 * page - for an ABPI entry, its answers sorted into the ABPI filter
 * categories. The key is on every dataset, null when there is nothing to
 * add, so the payload shape is the same for every partner.
 */
class DatasetPartnerExtrasTest extends TestCase
{
    use MockExternalApis {
        setUp as commonSetUp;
    }

    protected function setUp(): void
    {
        $this->commonSetUp();
        $this->disableObservers();
    }

    private function datasetWith(array $gwdm, string $partner): Dataset
    {
        $dataset = Dataset::factory()->for(Team::factory()->create())->create([
            'status' => Dataset::STATUS_ACTIVE,
            'partner_context' => $partner,
        ]);
        DatasetVersion::create([
            'dataset_id' => $dataset->id,
            'version' => 1,
            'patch' => null,
            'metadata' => ['gwdmVersion' => '2.3', 'metadata' => $gwdm],
            'gwdm_version' => '2.3',
            'title' => $gwdm['summary']['title'] ?? 'Example',
            'short_title' => $gwdm['summary']['title'] ?? 'Example',
        ]);

        return $dataset;
    }

    private function show(Dataset $dataset, string $partner)
    {
        return $this->json(
            'GET',
            "/api/v2/datasets/{$dataset->id}?schema_model=GWDM",
            [],
            ['Accept' => 'application/json', 'x-partner-context' => $partner],
        );
    }

    public function test_an_abpi_entry_comes_with_its_filter_categories(): void
    {
        $gwdm = json_decode(file_get_contents(base_path('tests/Unit/test_files/abpi/cohort_biobank.json')), true);
        $dataset = $this->datasetWith($gwdm, 'ABPI');

        $response = $this->show($dataset, 'ABPI');

        $response->assertStatus(200);
        $categories = $response->json('data.partner_extras.categories');
        $this->assertSame(['Cardiovascular', 'Metabolic & diabetes'], $categories['therapeuticArea']);
        $this->assertContains('Blood', $categories['sampleType']);
        $this->assertSame(['England'], $categories['nation']);
    }

    public function test_other_datasets_carry_the_key_empty(): void
    {
        $dataset = $this->datasetWith(['summary' => ['title' => 'Example dataset']], 'HDRUK');

        $response = $this->show($dataset, 'HDRUK');

        $response->assertStatus(200);
        $this->assertArrayHasKey('partner_extras', $response->json('data'));
        $this->assertNull($response->json('data.partner_extras'));
        $this->assertArrayNotHasKey('abpi_categories', $response->json('data'));
    }
}
