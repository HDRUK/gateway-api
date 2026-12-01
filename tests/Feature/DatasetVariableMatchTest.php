<?php

namespace Tests\Feature;

use App\Models\Dataset;
use App\Models\DatasetVersion;
use App\Models\SpatialCoverage;
use App\Services\Comparison\VariableAffinity;
use App\Services\Comparison\VariableAffinityFactory;
use Database\Seeders\PrukDemoSeeder;
use Tests\TestCase;

/**
 * POST /api/v2/datasets/compare/variables: links the variables of 2 to 4
 * datasets into groups, none of them the reference. Reads only, and scoped to
 * the caller's partner like any other dataset read.
 */
class DatasetVariableMatchTest extends TestCase
{
    private const URL = '/api/v2/datasets/compare/variables';

    private const PRUK = ['x-partner-context' => 'PRUK'];

    /** @var int[] */
    private array $ids;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['England', 'Northern Ireland', 'Scotland', 'Wales', 'Rest of the world'] as $region) {
            SpatialCoverage::firstOrCreate(['region' => $region]);
        }

        (new PrukDemoSeeder())->count(6)->run();
        $this->ids = Dataset::where('partner_context', 'PRUK')->orderBy('id')->pluck('id')->all();
    }

    private function link(array $ids, array $headers = self::PRUK)
    {
        return $this->postJson(self::URL, ['dataset_ids' => $ids], $headers);
    }

    /**
     * Replaces a dataset's variables with known ones, so the groups expected
     * don't depend on what the demo seeder happens to generate.
     *
     * @param  array<int, array{name: string, description?: string, dataType?: string}>  $columns
     */
    private function giveVariables(int $datasetId, array $columns, string $table = 'main'): void
    {
        $version = Dataset::find($datasetId)->latestVersion();
        $metadata = $version->metadata;
        $metadata['metadata']['structuralMetadata'] = [['name' => $table, 'columns' => $columns]];

        DatasetVersion::withoutEvents(fn () => $version->forceFill(['metadata' => $metadata])->save());
    }

    /** @param  string[]  $names */
    private function named(int $datasetId, array $names, string $table = 'main'): void
    {
        $this->giveVariables($datasetId, array_map(fn ($n) => ['name' => $n], $names), $table);
    }

    /** @return array<int, string[]> a group's member names by dataset position */
    private function byDataset(array $group): array
    {
        $by = [];
        foreach ($group['members'] as $member) {
            $by[$member['set']][] = $member['variable']['name'];
        }
        ksort($by);

        return $by;
    }

    /**
     * Swaps in a second opinion that answers every pair with $answer, and
     * records the document ids it was built from and the pairs it was asked.
     */
    private function secondOpinion(float $answer): object
    {
        $factory = new class($answer) extends VariableAffinityFactory implements VariableAffinity {
            public array $ids = [];

            public array $asked = [];

            public function __construct(private float $answer)
            {
            }

            public function make(array $ids): ?VariableAffinity
            {
                $this->ids = $ids;

                return $this;
            }

            public function between(array $pairs): array
            {
                $this->asked = [...$this->asked, ...$pairs];

                return array_map(fn () => $this->answer, $pairs);
            }
        };
        $this->app->instance(VariableAffinityFactory::class, $factory);

        return $factory;
    }

    // --- Regressions: what is refused, and what must not blow up ---

    public function test_it_takes_two_datasets_up_to_the_configured_limit(): void
    {
        config(['comparison.max_datasets' => 3]);

        $this->link([])->assertStatus(400);
        $this->link([$this->ids[0]])->assertStatus(400);
        $this->link(array_slice($this->ids, 0, 2))->assertOk();
        $this->link(array_slice($this->ids, 0, 3))->assertOk();
        $this->link(array_slice($this->ids, 0, 4))->assertStatus(400);
    }

    public function test_it_takes_four_datasets_by_default(): void
    {
        $this->link(array_slice($this->ids, 0, 4))->assertOk();
        $this->link(array_slice($this->ids, 0, 5))->assertStatus(400);
    }

    public function test_an_unknown_dataset_is_not_found_and_the_response_says_which(): void
    {
        $response = $this->link([$this->ids[0], 999999])->assertNotFound();

        $this->assertStringContainsString('999999', $response->json('message'));
    }

    public function test_a_dataset_from_another_partner_is_not_found(): void
    {
        Dataset::whereKey($this->ids[1])->update(['partner_context' => 'CRUK']);

        $this->link([$this->ids[0], $this->ids[1]])->assertNotFound();
    }

    public function test_a_dataset_with_no_variables_gives_an_empty_result_not_an_error(): void
    {
        [$a, $b, $c] = $this->ids;
        $this->named($a, ['age', 'sex']);
        $this->giveVariables($b, []);
        $this->named($c, ['age']);

        $data = $this->link([$a, $b, $c])->assertOk()->json('data');

        $this->assertSame(0, $data['datasets'][1]['variableCount']);
        $this->assertEquals(0.0, $data['coverage'][1]['share']);
        $this->assertSame([], $data['unlinked'][1]);
    }

    // --- Happy path ---

    public function test_it_groups_variables_across_four_datasets_with_no_reference(): void
    {
        [$a, $b, $c, $d] = array_slice($this->ids, 0, 4);
        $this->named($a, ['age']);
        $this->named($b, ['age', 'resting_pulse_rate']);
        $this->named($c, ['age', 'resting_pulse_rate']);
        $this->named($d, ['age', 'postcode']);

        $data = $this->link([$a, $b, $c, $d])->assertOk()->assertJsonPath('message', 'success')->json('data');

        $spans = array_map(fn ($g) => array_keys($this->byDataset($g)), $data['groups']);
        // "age" is in all four; the pulse rate links the two datasets that have it,
        // though the first, the one that would be the reference, has none.
        $this->assertSame([[0, 1, 2, 3], [1, 2]], $spans);
        $this->assertSame(['postcode'], array_column($data['unlinked'][3], 'name'));
    }

    public function test_the_datasets_come_back_in_the_order_asked_for_with_their_variable_counts_and_coverage(): void
    {
        [$a, $b, $c] = $this->ids;
        $this->named($a, ['age', 'sex', 'ethnicity']);
        $this->named($b, ['age']);
        $this->named($c, ['age', 'sex']);

        $data = $this->link([$c, $a, $b])->assertOk()->json('data');

        $this->assertSame([$c, $a, $b], array_column($data['datasets'], 'id'));
        $this->assertSame([2, 3, 1], array_column($data['datasets'], 'variableCount'));
        $this->assertArrayHasKey('title', $data['datasets'][0]);
        $this->assertArrayHasKey('publisherName', $data['datasets'][0]);
        $this->assertSame(['matched' => 2, 'total' => 2, 'share' => 1], $data['coverage'][0]);
        $this->assertSame(['matched' => 2, 'total' => 3, 'share' => 0.6667], $data['coverage'][1]);
        $this->assertSame(['matched' => 1, 'total' => 1, 'share' => 1], $data['coverage'][2]);
    }

    public function test_several_variables_linked_to_one_come_back_as_one_group_with_how_close_each_is(): void
    {
        [$a, $b] = $this->ids;
        $this->named($a, ['weight_kg', 'weight_lb', 'height_cm']);
        $this->named($b, ['weight']);

        $data = $this->link([$a, $b])->assertOk()->json('data');

        $this->assertCount(1, $data['groups']);
        $group = $data['groups'][0];
        $this->assertSame('weight', $group['label']);
        $by = $this->byDataset($group);
        $this->assertEqualsCanonicalizing(['weight_kg', 'weight_lb'], $by[0]);
        $this->assertSame(['weight'], $by[1]);
        $this->assertTrue($group['members'][0]['centre']);
        $this->assertSame(['variable', 'score', 'centre', 'exact', 'ignored', 'set', 'position'], array_keys($group['members'][0]));
        $this->assertSame(['table', 'name', 'description', 'dataType'], array_keys($group['members'][0]['variable']));
    }

    public function test_a_link_by_words_alone_is_dropped_when_the_embeddings_say_the_variables_differ(): void
    {
        [$a, $b] = $this->ids;
        $this->named($a, ['bmi']);
        $this->named($b, ['pgs_bmi']);
        $opinion = $this->secondOpinion(0.7);

        $data = $this->link([$a, $b])->assertOk()->json('data');

        $this->assertSame([], $data['groups']);
        $this->assertSame(['bmi'], array_column($data['unlinked'][0], 'name'));
        $this->assertSame(['pgs_bmi'], array_column($data['unlinked'][1], 'name'));
        $this->assertSame([[0, 0, 1, 0]], $opinion->asked);
    }

    public function test_the_embeddings_are_asked_by_each_variables_index_document_id(): void
    {
        [$a, $b] = $this->ids;
        $this->named($a, ['age', 'bmi']);
        $this->named($b, ['pgs_bmi']);
        $opinion = $this->secondOpinion(0.9);

        $this->link([$a, $b])->assertOk();

        // "{dataset}-{table}-{column}": what VariableIndex files each variable under.
        $this->assertSame([["{$a}-0-0", "{$a}-0-1"], ["{$b}-0-0"]], $opinion->ids);
    }

    public function test_without_the_search_index_links_stand_on_their_words(): void
    {
        [$a, $b] = $this->ids;
        $this->named($a, ['bmi']);
        $this->named($b, ['pgs_bmi']);

        $data = $this->link([$a, $b])->assertOk()->json('data');

        // The test environment has no Typesense: the check is off, not failing.
        $this->assertCount(1, $data['groups']);
    }

    public function test_it_runs_on_seeded_datasets_as_they_are(): void
    {
        $data = $this->link(array_slice($this->ids, 0, 4))->assertOk()->json('data');

        $this->assertCount(4, $data['coverage']);
        $this->assertCount(4, $data['unlinked']);
        foreach ($data['datasets'] as $position => $dataset) {
            $this->assertSame($dataset['variableCount'], $data['coverage'][$position]['total']);
        }
        // Every variable is in a group, or unlinked: none lost, none counted twice.
        foreach ($data['datasets'] as $position => $dataset) {
            $grouped = 0;
            foreach ($data['groups'] as $group) {
                $grouped += count(array_filter($group['members'], fn ($m) => $m['set'] === $position));
            }
            $this->assertSame($dataset['variableCount'], $grouped + count($data['unlinked'][$position]));
        }
    }
}
