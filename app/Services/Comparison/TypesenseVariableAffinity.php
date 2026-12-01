<?php

namespace App\Services\Comparison;

use App\Services\TypesenseService;
use Psr\Log\LoggerInterface;

/**
 * Cosine similarity of two variables' embeddings in the variables index
 * (App\Services\Search\VariableIndex), which embeds each variable's readable
 * name and description. Vectors are fetched once per variable, in batches.
 *
 * "Can't say" (null) when a vector is missing (not indexed yet, or the dataset
 * isn't in the index) or Typesense can't be reached: the variables comparison
 * works without the index, so this only ever refines it.
 */
class TypesenseVariableAffinity implements VariableAffinity
{
    private const BATCH = 100;

    /**
     * @param  array<int, array<int, string>>  $ids  the index document id of each variable, by dataset then position
     */
    public function __construct(
        private readonly TypesenseService $typesense,
        private readonly string $collection,
        private readonly array $ids,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    public function between(array $pairs): array
    {
        $documentOf = fn (int $set, int $position) => $this->ids[$set][$position] ?? null;

        $wanted = [];
        foreach ($pairs as [$setA, $positionA, $setB, $positionB]) {
            foreach ([$documentOf($setA, $positionA), $documentOf($setB, $positionB)] as $id) {
                if ($id !== null) {
                    $wanted[$id] = true;
                }
            }
        }

        try {
            $vectors = $this->vectors(array_keys($wanted));
        } catch (\Throwable $e) {
            $this->logger?->warning('TypesenseVariableAffinity: embeddings unavailable, links left as found by their words', [
                'error' => $e->getMessage(),
            ]);

            return array_map(fn () => null, $pairs);
        }

        return array_map(function (array $pair) use ($documentOf, $vectors) {
            [$setA, $positionA, $setB, $positionB] = $pair;
            $a = $vectors[$documentOf($setA, $positionA) ?? ''] ?? null;
            $b = $vectors[$documentOf($setB, $positionB) ?? ''] ?? null;

            return $a === null || $b === null ? null : $this->cosine($a, $b);
        }, $pairs);
    }

    /**
     * @param  string[]  $ids
     * @return array<string, float[]>
     */
    private function vectors(array $ids): array
    {
        $vectors = [];
        foreach (array_chunk($ids, self::BATCH) as $batch) {
            $result = $this->typesense->rawSearch($this->collection, '*', [
                'filter_by' => 'id:=['.implode(',', array_map(fn (string $id) => '`'.str_replace('`', '', $id).'`', $batch)).']',
                'include_fields' => 'id,embedding',
                'per_page' => count($batch),
            ]);

            foreach ($result['hits'] ?? [] as $hit) {
                $document = $hit['document'] ?? [];
                if (isset($document['id'], $document['embedding']) && is_array($document['embedding'])) {
                    $vectors[(string) $document['id']] = $document['embedding'];
                }
            }
        }

        return $vectors;
    }

    /** @param  float[]  $a @param  float[]  $b */
    private function cosine(array $a, array $b): ?float
    {
        $dot = $normA = $normB = 0.0;
        foreach ($a as $i => $x) {
            $y = $b[$i] ?? 0.0;
            $dot += $x * $y;
            $normA += $x * $x;
            $normB += $y * $y;
        }

        return $normA > 0 && $normB > 0 ? $dot / sqrt($normA * $normB) : null;
    }
}
