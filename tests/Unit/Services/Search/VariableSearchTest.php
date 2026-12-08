<?php

namespace Tests\Unit\Services\Search;

use App\Context\PartnerContext;
use App\Http\Requests\Search\VariableSearch as VariableSearchRequest;
use App\Services\Search\VariableIndex;
use App\Services\Search\VariableSearch;
use App\Services\TypesenseService;
use Illuminate\Support\Facades\Validator;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class VariableSearchTest extends TestCase
{
    private function hit(int $datasetId, string $name, float $distance, int $textMatch = 0): array
    {
        return [
            'document' => [
                'id' => "{$datasetId}-0-{$name}",
                'dataset_id' => (string) $datasetId,
                'datasetTitle' => "Study {$datasetId}",
                'publisherName' => 'Example Custodian',
                'tableName' => 'Questionnaire',
                'name' => $name,
                'description' => "About {$name}.",
                'dataType' => 'integer',
            ],
            'text_match' => $textMatch,
            'text_match_info' => ['tokens_matched' => $textMatch > 0 ? 2 : 0],
            'vector_distance' => $distance,
        ];
    }

    private function group(int $datasetId, array $hits): array
    {
        return ['group_key' => [(string) $datasetId], 'hits' => $hits];
    }

    private function service(array $results, ?array &$searches = null, array $datasetHits = []): VariableSearch
    {
        $typesense = Mockery::mock(TypesenseService::class);
        $typesense->shouldReceive('multiSearch')
            ->once()
            ->andReturnUsing(function (array $sent) use ($results, &$searches) {
                $searches = $sent;

                return ['results' => $results];
            });
        $typesense->shouldReceive('rawSearch')->andReturn(['hits' => $datasetHits]);

        $partner = Mockery::mock(PartnerContext::class);
        $partner->shouldReceive('getPartner')->andReturn('PRUK');

        return new VariableSearch($typesense, $partner);
    }

    public function test_searches_are_scoped_to_the_partner_and_threshold(): void
    {
        $searches = null;
        $service = $this->service([['grouped_hits' => []]], $searches);

        $service->search(['blood pressure']);

        $this->assertSame(VariableIndex::collectionName(), $searches[0]['collection']);
        $this->assertSame('partnerContext:=[`PRUK`]', $searches[0]['filter_by']);
        $this->assertStringContainsString('distance_threshold: 0.7', $searches[0]['vector_query']);
        $this->assertSame('dataset_id', $searches[0]['group_by']);
    }

    public function test_variable_hits_still_leave_out_only_the_embedding(): void
    {
        $searches = null;
        $service = $this->service([['grouped_hits' => []]], $searches);

        $service->search(['blood pressure']);

        $this->assertSame('embedding', $searches[0]['exclude_fields']);
    }

    public function test_a_match_carries_the_variable_fields(): void
    {
        $service = $this->service([
            ['grouped_hits' => [$this->group(7, [$this->hit(7, 'sbp', 0.31234, 1)])]],
        ]);

        $this->assertSame([[
            'id' => '7-0-sbp',
            'table' => 'Questionnaire',
            'name' => 'sbp',
            'description' => 'About sbp.',
            'dataType' => 'integer',
            'matchedBy' => 'words',
            'distance' => 0.312,
        ]], $service->search(['blood pressure'])['datasets'][0]['matches'][0]);
    }

    public function test_label_reads_a_column_name_as_words(): void
    {
        $this->assertSame('ghq12 score', VariableIndex::labelFor('ghq12_score'));
        $this->assertSame('Birth weight g', VariableIndex::labelFor('Birth.weight-g'));
    }

    #[DataProvider('requestCases')]
    public function test_request_validation(array $data, bool $passes): void
    {
        $validator = Validator::make($data, VariableSearchRequest::create('/', 'POST', $data)->rules());

        $this->assertSame($passes, ! $validator->fails());
    }

    public static function requestCases(): array
    {
        return [
            'two terms' => [['terms' => ['pregnancy outcomes', 'depression']], true],
            'compare mode' => [['terms' => ['bmi'], 'match' => 'any', 'dataset_ids' => [1, 2]], true],
            'no terms' => [['terms' => []], false],
            'compare with no terms yet' => [['dataset_ids' => [1, 2]], true],
            'too many terms' => [['terms' => ['a1', 'b2', 'c3', 'd4', 'e5', 'f6', 'g7']], false],
            'duplicate terms' => [['terms' => ['BMI', 'bmi']], false],
            'filter syntax' => [['terms' => ['bmi`] || x:=[`']], false],
            'unknown match' => [['terms' => ['bmi'], 'match' => 'most'], false],
            'bad dataset id' => [['terms' => ['bmi'], 'dataset_ids' => ['abc']], false],
        ];
    }
}
