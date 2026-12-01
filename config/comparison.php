<?php

/*
| POST /api/v2/datasets/compare scores each metadata field of two datasets from
| 0 (nothing in common) to 1 (the same), by a method suited to the field's type
| (App\Services\Comparison\FieldComparator). A score of 1 is "identical"; one
| at or above the boundary below is "similar"; anything lower is "different".
| The boundaries are returned with every response so a client can explain a call.
*/

return [
    // The most datasets one comparison takes (at least two). The first is the
    // reference the others are compared with. Keep the client's
    // NEXT_PUBLIC_COMPARE_MAX_DATASETS the same.
    'max_datasets' => (int) env('COMPARISON_MAX_DATASETS', 4),

    'thresholds' => [
        'text' => 0.5,   // cosine similarity of word counts
        'list' => 0.5,   // shared items over all distinct items (Jaccard)
        'range' => 0.5,  // overlap over combined span
        'count' => 0.8,  // smaller over larger: within a fifth of each other
        'exact' => 1.0,  // all or nothing: no similar band
    ],

    // POST /api/v2/datasets/compare/variables links variables that are alike
    // (App\Services\Comparison\VariableMatcher); see docs/FEATURES/variable-matching.md.
    'variables' => [
        // Word score (0 to 1) from which two variables link. 0.6 keeps
        // "date_of_birth" and "date_of_death" (0.5) apart.
        'match_from' => (float) env('COMPARISON_VARIABLE_MATCH_FROM', 0.6),

        // Embedding similarity below which a link resting on words alone is
        // dropped ("bmi" and "pgs_bmi"). Tuned on demo data only, where it sits
        // just under the weakest true match (0.82): tune it on real data. Needs
        // the variables index; 0 turns it off.
        'embedding_min' => (float) env('COMPARISON_VARIABLE_EMBEDDING_MIN', 0.8),
    ],
];
