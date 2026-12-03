<?php

namespace Tests\Feature;

use App\Models\Dataset;
use App\Models\DatasetVersion;
use App\Models\Team;
use Tests\TestCase;
use Tests\Traits\MockExternalApis;

/**
 * The dataset search collection carries each partner extension's own
 * fields, and a record's document carries its partner's values for them.
 */
class PartnerSearchFieldsTest extends TestCase
{
    use MockExternalApis {
        setUp as commonSetUp;
    }

    protected function setUp(): void
    {
        $this->commonSetUp();
        $this->disableObservers();
    }

    private function version(array $gwdm, string $partner): DatasetVersion
    {
        $dataset = Dataset::factory()->for(Team::factory()->create())->create([
            'status' => Dataset::STATUS_ACTIVE,
            'partner_context' => $partner,
        ]);

        return DatasetVersion::create([
            'dataset_id' => $dataset->id,
            'version' => 1,
            'patch' => null,
            'metadata' => ['gwdmVersion' => '2.3', 'metadata' => $gwdm],
            'gwdm_version' => '2.3',
            'title' => $gwdm['summary']['title'] ?? 'Example',
            'short_title' => $gwdm['summary']['title'] ?? 'Example',
        ]);
    }

    public function test_the_collection_has_the_partner_fields(): void
    {
        $fields = array_column((new DatasetVersion())->typesenseCollectionSchema()['fields'], null, 'name');

        $this->assertTrue($fields['abpiTherapeuticArea']['facet']);
        $this->assertTrue($fields['abpiIndustryAccess']['facet']);
    }

    public function test_a_partner_record_is_indexed_with_its_partner_fields(): void
    {
        $gwdm = json_decode(file_get_contents(base_path('tests/Unit/test_files/abpi/cohort_biobank.json')), true);

        $document = $this->version($gwdm, 'ABPI')->fresh()->toSearchableArray();

        $this->assertSame(['Cardiovascular', 'Metabolic & diabetes'], $document['abpiTherapeuticArea']);
        $this->assertSame('Yes', $document['abpiIndustryAccess']);
    }

    public function test_other_records_are_indexed_without_them(): void
    {
        $document = $this->version(['summary' => ['title' => 'Example dataset']], 'HDRUK')->fresh()->toSearchableArray();

        $this->assertEmpty(preg_grep('/^abpi/', array_keys($document)));
    }
}
