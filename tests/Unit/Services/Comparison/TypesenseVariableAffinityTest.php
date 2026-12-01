<?php

namespace Tests\Unit\Services\Comparison;

use App\Services\Comparison\TypesenseVariableAffinity;
use App\Services\TypesenseService;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;

/**
 * The second opinion, from the variables index's embeddings: cosine similarity
 * of two variables' vectors, fetched in batches, and "can't say" (null) when a
 * vector is missing or Typesense cannot be reached.
 */
class TypesenseVariableAffinityTest extends TestCase
{
    /**
     * A Typesense that holds the given vectors by document id, and records the
     * searches it is asked.
     *
     * @param  array<string, float[]>  $vectors
     */
    private function typesense(array $vectors, bool $down = false): object
    {
        return new class($vectors, $down) extends TypesenseService {
            /** @var array<int, array{0: string, 1: string, 2: array}> */
            public array $searches = [];

            public function __construct(private array $vectors, private bool $down)
            {
            }

            public function rawSearch(string $collection, string $query, array $params = []): array
            {
                $this->searches[] = [$collection, $query, $params];
                if ($this->down) {
                    throw new \RuntimeException('connection refused');
                }
                preg_match_all('/`([^`]+)`/', $params['filter_by'], $m);
                $hits = [];
                foreach ($m[1] as $id) {
                    if (isset($this->vectors[$id])) {
                        $hits[] = ['document' => ['id' => $id, 'embedding' => $this->vectors[$id]]];
                    }
                }

                return ['hits' => $hits];
            }
        };
    }

    private function affinity(object $typesense, array $ids, ?LoggerInterface $logger = null): TypesenseVariableAffinity
    {
        return new TypesenseVariableAffinity($typesense, 'dataset_variables', $ids, $logger);
    }

    public function test_it_gives_the_cosine_similarity_of_the_two_vectors(): void
    {
        $typesense = $this->typesense(['1-0-0' => [1.0, 0.0], '2-0-0' => [1.0, 1.0], '3-0-0' => [0.0, 1.0]]);
        $affinity = $this->affinity($typesense, [[0 => '1-0-0'], [0 => '2-0-0', 1 => '3-0-0']]);

        $answers = $affinity->between([[0, 0, 1, 0], [0, 0, 1, 1], [1, 0, 1, 1]]);

        $this->assertEqualsWithDelta(0.7071, $answers[0], 1e-4);
        $this->assertEqualsWithDelta(0.0, $answers[1], 1e-9);
        $this->assertEqualsWithDelta(0.7071, $answers[2], 1e-4);
    }

    public function test_it_asks_for_each_vector_once_in_batches_not_one_search_per_pair(): void
    {
        $vectors = [];
        $ids = [[], []];
        $pairs = [];
        foreach (range(0, 249) as $i) {
            $vectors["a{$i}"] = [1.0, 0.0];
            $vectors["b{$i}"] = [0.0, 1.0];
            $ids[0][$i] = "a{$i}";
            $ids[1][$i] = "b{$i}";
            $pairs[] = [0, $i, 1, $i];
            $pairs[] = [0, $i, 1, ($i + 1) % 250];
        }
        $typesense = $this->typesense($vectors);

        $this->affinity($typesense, $ids)->between($pairs);

        // 500 distinct variables in batches of 100, however many pairs they make.
        $this->assertCount(5, $typesense->searches);
        $this->assertSame('dataset_variables', $typesense->searches[0][0]);
        $this->assertSame('id,embedding', $typesense->searches[0][2]['include_fields']);
        $this->assertSame(100, $typesense->searches[0][2]['per_page']);
    }

    public function test_a_variable_with_no_vector_gives_null_for_its_pairs_only(): void
    {
        $typesense = $this->typesense(['a' => [1.0, 0.0], 'b' => [1.0, 0.0]]);
        $affinity = $this->affinity($typesense, [['a', 'missing'], ['b']]);

        $answers = $affinity->between([[0, 0, 1, 0], [0, 1, 1, 0]]);

        $this->assertEqualsWithDelta(1.0, $answers[0], 1e-9);
        $this->assertNull($answers[1]);
    }

    public function test_an_all_zero_vector_gives_null_not_a_division_by_zero(): void
    {
        $typesense = $this->typesense(['a' => [0.0, 0.0], 'b' => [1.0, 0.0]]);

        $answers = $this->affinity($typesense, [['a'], ['b']])->between([[0, 0, 1, 0]]);

        $this->assertSame([null], $answers);
    }

    public function test_typesense_being_unreachable_gives_null_for_every_pair_not_an_error(): void
    {
        $typesense = $this->typesense(['a' => [1.0, 0.0]], down: true);
        $logger = new class extends AbstractLogger {
            public array $records = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->records[] = [$level, $context];
            }
        };

        $answers = $this->affinity($typesense, [['a'], ['a']], $logger)->between([[0, 0, 1, 0], [1, 0, 0, 0]]);

        $this->assertSame([null, null], $answers);
        // Said once, with why: a quietly degraded comparison would be hard to explain.
        $this->assertCount(1, $logger->records);
        $this->assertSame('warning', $logger->records[0][0]);
        $this->assertSame('connection refused', $logger->records[0][1]['error']);
    }

}
