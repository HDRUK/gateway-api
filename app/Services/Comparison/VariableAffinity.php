<?php

namespace App\Services\Comparison;

/**
 * A second opinion on whether two variables are alike, from something other
 * than their words: what the search index's embeddings make of them. The
 * matcher reads words, so "pgs_bmi" (a polygenic score) and "bmi" look alike to
 * it; this is how it can be told they are not.
 *
 * It can only say "no": a pair it knows nothing about (null) is left as the
 * words found it.
 */
interface VariableAffinity
{
    /**
     * @param  array<int|string, array{0: int, 1: int, 2: int, 3: int}>  $pairs  [dataset A, position in it, dataset B, position in it], by the order the datasets were given in
     * @return array<int|string, ?float> for each of the pairs' keys, 0 (unrelated) to 1 (the same), or null when it cannot say
     */
    public function between(array $pairs): array;
}
