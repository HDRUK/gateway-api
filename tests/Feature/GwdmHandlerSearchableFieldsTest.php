<?php

namespace Tests\Feature;

use App\Http\Requests\Search\Search;
use App\Models\DatasetVersion;
use App\Services\Gwdm\GwdmHandlerFactory;
use App\Services\Search\WaveIndex;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

/**
 * The Typesense fields advanced search filters on: the age range bounds and
 * access timescale every GWDM version has, and the GWDM 2.3 population
 * fields. Uses the fictional PRUK sample, which has all of them.
 */
class GwdmHandlerSearchableFieldsTest extends TestCase
{
    private function prukEnvelope(): array
    {
        $sample = json_decode(
            file_get_contents(base_path('tests/Unit/test_files/pruk_dummy_data/dataset_01.json')),
            true
        );

        return ['gwdmVersion' => '2.3', 'metadata' => $sample['metadata']];
    }

    public function test_indexes_the_population_and_access_fields_of_a_gwdm_2_3_record(): void
    {
        $fields = (new GwdmHandlerFactory())->resolve('2.3')->toSearchableFields($this->prukEnvelope());

        $this->assertSame(20, $fields['ageRangeMin']);
        $this->assertSame(55, $fields['ageRangeMax']);
        $this->assertSame('2-6 months', $fields['deliveryLeadTime']);
        $this->assertSame('Contact wave', $fields['waveType']);
        $this->assertSame('Closed', $fields['recruitmentStatus']);
        $this->assertSame('Every 3-5 years', $fields['followUpFrequency']);
        $this->assertTrue($fields['isLongitudinal']);
        $this->assertFalse($fields['isFamilyBased']);
    }

    public function test_leaves_missing_or_unparseable_values_null(): void
    {
        $envelope = $this->prukEnvelope();
        data_set($envelope, 'metadata.coverage.typicalAgeRange', '18+');
        data_set($envelope, 'metadata.accessibility.access.deliveryLeadTime', ' ');
        data_forget($envelope, 'metadata.population.studyDesign');

        $fields = (new GwdmHandlerFactory())->resolve('2.3')->toSearchableFields($envelope);

        $this->assertNull($fields['ageRangeMin']);
        $this->assertNull($fields['ageRangeMax']);
        $this->assertNull($fields['deliveryLeadTime']);
        $this->assertNull($fields['isLongitudinal']);
        $this->assertNull($fields['isFamilyBased']);
    }

    public function test_earlier_versions_index_the_age_range_but_no_population_fields(): void
    {
        $envelope = $this->prukEnvelope();
        $envelope['gwdmVersion'] = '2.0';

        $fields = (new GwdmHandlerFactory())->resolve('2.0')->toSearchableFields($envelope);

        $this->assertSame(20, $fields['ageRangeMin']);
        $this->assertArrayNotHasKey('waveType', $fields);
        $this->assertArrayNotHasKey(WaveIndex::FIELD, $fields);
        $this->assertSame([], (new GwdmHandlerFactory())->resolve('2.0')->waveOfStudyPids($envelope));
        $this->assertFalse($fields[WaveIndex::IS_WAVE]);
    }

    public function test_a_gwdm_2_3_wave_names_the_study_it_belongs_to(): void
    {
        $pids = (new GwdmHandlerFactory())->resolve('2.3')->waveOfStudyPids($this->prukEnvelope());

        $this->assertSame(['15d9061c-f0c3-5475-8e94-4cd8c8404db6'], $pids);
    }

    public function test_names_each_study_once_and_skips_entries_without_a_pid(): void
    {
        $envelope = $this->prukEnvelope();
        data_set($envelope, 'metadata.linkage.datasetLinkage.waveOf', [
            ['pid' => 'first-study'],
            ['pid' => ' '],
            ['pid' => null, 'title' => 'Named only', 'url' => 'https://example.org/study'],
            ['pid' => 'first-study'],
            ['pid' => 'second-study'],
        ]);

        $pids = (new GwdmHandlerFactory())->resolve('2.3')->waveOfStudyPids($envelope);

        $this->assertSame(['first-study', 'second-study'], $pids);
    }

    public function test_a_gwdm_2_3_record_that_is_no_wave_names_no_study(): void
    {
        $pids = (new GwdmHandlerFactory())->resolve('2.3')->waveOfStudyPids($this->abpiEnvelope());

        $this->assertSame([], $pids);
    }

    public function test_indexes_the_studies_a_gwdm_2_3_wave_names(): void
    {
        $fields = (new GwdmHandlerFactory())->resolve('2.3')->toSearchableFields($this->prukEnvelope());

        $this->assertSame(['15d9061c-f0c3-5475-8e94-4cd8c8404db6'], $fields[WaveIndex::FIELD]);
    }

    public function test_a_gwdm_2_3_record_with_a_wave_of_is_a_wave(): void
    {
        $fields = (new GwdmHandlerFactory())->resolve('2.3')->toSearchableFields($this->prukEnvelope());

        $this->assertTrue($fields[WaveIndex::IS_WAVE]);
    }

    public function test_a_wave_of_entry_without_a_pid_still_makes_a_wave(): void
    {
        $envelope = $this->prukEnvelope();
        data_set($envelope, 'metadata.linkage.datasetLinkage.waveOf', [['url' => 'https://example.com/study']]);

        $fields = (new GwdmHandlerFactory())->resolve('2.3')->toSearchableFields($envelope);

        $this->assertTrue($fields[WaveIndex::IS_WAVE]);
    }

    public function test_a_gwdm_2_3_record_without_a_wave_of_is_no_wave(): void
    {
        $handler = (new GwdmHandlerFactory())->resolve('2.3');
        $emptyWaveOf = $this->prukEnvelope();
        data_set($emptyWaveOf, 'metadata.linkage.datasetLinkage.waveOf', []);

        $this->assertFalse($handler->toSearchableFields($this->abpiEnvelope())[WaveIndex::IS_WAVE]);
        $this->assertFalse($handler->toSearchableFields($emptyWaveOf)[WaveIndex::IS_WAVE]);
    }

    public function test_the_collection_can_filter_and_facet_on_waves(): void
    {
        $fields = array_column((new DatasetVersion())->typesenseCollectionSchema()['fields'], null, 'name');

        $this->assertSame('bool', $fields[WaveIndex::IS_WAVE]['type']);
        $this->assertTrue($fields[WaveIndex::IS_WAVE]['facet']);
    }

    public function test_the_collection_can_filter_and_facet_on_study_pids(): void
    {
        $fields = array_column((new DatasetVersion())->typesenseCollectionSchema()['fields'], null, 'name');

        $this->assertSame('string[]', $fields[WaveIndex::FIELD]['type']);
        $this->assertTrue($fields[WaveIndex::FIELD]['facet']);
    }

    private function abpiEnvelope(): array
    {
        $metadata = json_decode(
            file_get_contents(base_path('tests/Unit/test_files/abpi/cohort_biobank.json')),
            true
        );

        return ['gwdmVersion' => '2.3', 'metadata' => $metadata];
    }

    // A partner's own filters come from its extension, not the GWDM handler
    // (see Tests\Unit\Partners\Abpi\AbpiExtensionTest).
    public function test_leaves_a_partners_own_filters_to_its_extension(): void
    {
        $fields = (new GwdmHandlerFactory())->resolve('2.3')->toSearchableFields($this->abpiEnvelope());

        $this->assertEmpty(preg_grep('/^abpi/', array_keys($fields)));
    }

    public function test_a_cohort_biobank_record_is_a_searchable_dataset(): void
    {
        $this->assertTrue((new GwdmHandlerFactory())->resolve('2.3')->isDatasetRecord($this->abpiEnvelope()));
    }

    public function test_search_request_rejects_an_invalid_advanced_tree(): void
    {
        $data = [
            'type' => 'datasets',
            'advanced' => ['rules' => [['field' => 'partnerContext', 'op' => 'any', 'values' => ['HDRUK']]]],
        ];

        $validator = Validator::make($data, Search::create('/', 'POST', $data)->rules());

        $this->assertTrue($validator->fails());
        $this->assertArrayHasKey('advanced', $validator->errors()->toArray());
    }

    public function test_search_request_accepts_a_valid_advanced_tree(): void
    {
        $data = [
            'type' => 'datasets',
            'advanced' => [
                'match' => 'any',
                'rules' => [['field' => 'ageRange', 'op' => 'overlaps', 'from' => 60]],
            ],
        ];

        $validator = Validator::make($data, Search::create('/', 'POST', $data)->rules());

        $this->assertFalse($validator->fails());
    }
}
