# Variable matching

`POST /api/v2/datasets/compare/variables` links the variables (structural
metadata columns) of **2 to 4** datasets into groups of variables that are
alike. It is the API behind the "Matched variables" tab of the PRUK comparison
page.

**No dataset is the reference.** Every dataset is matched to every other, so a
variable only some datasets hold still groups among those that do. The order
asked for only sets the order the datasets come back in.

This differs from the [metadata comparison](dataset-comparison.md), though it
shares its scoring (`FieldComparator`): metadata fields line up by path, whereas
variables have no shared key, so the correspondences have to be found.

```sh
curl -X POST localhost:8000/api/v2/datasets/compare/variables \
  -H 'Content-Type: application/json' -H 'x-partner-context: PRUK' \
  -d '{"dataset_ids": [11, 12, 13, 14]}'
```

## Request

`dataset_ids`: 2 to `comparison.max_datasets` distinct positive integers, the
same rules as the metadata comparison (`CompareDatasets`). Datasets must be
active and visible to the caller's partner, otherwise 404 naming the ids. Each
dataset's latest version is read.

## Response

```jsonc
{
  "message": "success",
  "data": {
    "datasets": [            // in the order asked for; a dataset's position is its "set"
      { "id": 11, "title": "…", "publisherName": "…", "variableCount": 31 }
    ],
    "matchFrom": 0.6,
    "groups": [              // spanning the most datasets first, then the largest
      {
        "label": "word recall",  // the words every member shares
        "score": 0.81,           // mean of the members' scores against the centre
        "members": [             // the centre first
          { "variable": { "table": "…", "name": "word_recall_immediate", "description": "…", "dataType": "integer" },
            "score": 1, "centre": true,  "exact": true,  "ignored": [],     "set": 0, "position": 4 },
          { "variable": { "name": "w1_word_recall_immediate", … },
            "score": 1, "centre": false, "exact": false, "ignored": ["w1"], "set": 1, "position": 9 }
        ]
      }
    ],
    "coverage": [ { "matched": 30, "total": 31, "share": 0.9677 } ],  // per dataset
    "unlinked": [ [ /* per dataset: variables in no group */ ] ]
  }
}
```

- A variable is in one group or in `unlinked`, never both.
- `coverage` counts a variable as matched when its group reaches another
  dataset. Related variables within one dataset are linked, but not matched.
- **A `score` of 1 is not "the same variable".** It means the words matched
  once something was set aside. `exact` says whether the name is the centre's
  (case and separators aside); `ignored` lists name words set aside to link it,
  its own or the centre's, such as a `w1` prefix.

## How variables are linked

`App\Services\Comparison\VariableMatcher::link()`, which touches no database.

**Scoring two variables:**

1. **Name**, as lower case words: camelCase, separators and acronyms split;
   letters and digits stay together (`ghq12`). Word cosine, stop words ignored.
2. **Series number.** A number or wave marker after the first word (`_3`, `_w2`,
   `_wave2`, `_q7`) is set aside. Different numbers never link (`ghq12_item_3`
   is not `ghq12_item_4`); the same number links across spellings (`phq9_1`,
   `PHQ9_Q1`). One numbered and one not is scored down by 10%.
3. **Description**, only when both have at least four content words. It can link
   names that differ, capped at 0.95.
4. The score is the better of the two. Variables link from `matchFrom`.

**A dataset's habits are not a variable's meaning:**

- A name word in half or more of one dataset's variables is that dataset's
  prefix (`w1` on every wave 1 variable) and is dropped, unless nothing would be
  left. So `w1_age` and `age` read as the same words.
- A description word in a quarter or more of all the variables is boilerplate
  ("Collected at wave 1. 82% complete") and is dropped.
- Both need at least 5 variables.

**Grouping.** A group is a *star*: a centre (the variable with the most links)
and every unclaimed variable linked directly to it. Not the connected set, which
would chain A~B~C~D into one meaningless group.

**The embedding veto.** Words can't tell `bmi` from `pgs_bmi` (a polygenic
score). When the variables index is available, a link that rests on words alone
(names that differ, score below 1) is dropped if the two variables' embeddings
are less than `COMPARISON_VARIABLE_EMBEDDING_MIN` similar. Each *kind* of link
(the same two names, in any datasets) is judged on its mean, so a borderline
kind is kept or dropped everywhere, not half and half. The embeddings only ever
remove links. If a vector is missing, or Typesense can't be reached, the link
stands and a warning is logged (`TypesenseVariableAffinity`); the check is off
when the index is disabled (`VariableAffinityFactory`).

## Configuration

| Setting | Default | |
| --- | --- | --- |
| `COMPARISON_MAX_DATASETS` | 4 | Shared with the metadata comparison. Keep the client's `NEXT_PUBLIC_COMPARE_MAX_DATASETS` the same. |
| `COMPARISON_VARIABLE_MATCH_FROM` | 0.6 | Word score from which variables link. At 0.6, `date_of_birth` and `date_of_death` (0.5) stay apart. |
| `COMPARISON_VARIABLE_EMBEDDING_MIN` | 0.8 | The embedding veto. 0 turns it off. |

## Known limits

Tuned on synthetic data (the [PRUK demo data](pruk-demo-data.md)) only.

- **The embedding threshold is thin.** In the demo data the same variable scores
  0.82 to 1.0 against itself across datasets and `pgs_bmi` against `bmi` up to
  0.80. Real data describing a variable differently in different datasets will
  score true matches lower: tune 0.8 on real examples.
- **Words find links; meaning only removes them.** `dob` and `date_of_birth`
  don't link unless their descriptions do.
- **Generic words can still link.** Three-word names differing in one word
  score 0.67 and link.
- **Stars leave stragglers.** A variable linked only to a group's members, not
  its centre, is left out of it.
- **Cost grows with datasets × variables.** Four demo datasets take
  milliseconds; four datasets of thousands of variables each are untested.

## Tests

- `tests/Unit/Services/Comparison/VariableLinkTest.php`: scoring, grouping, no
  reference, the prefix and boilerplate rules, `exact`/`ignored`, the veto.
- `tests/Unit/Services/Comparison/TypesenseVariableAffinityTest.php`: cosine,
  batching, and "can't say" when a vector or Typesense is missing.
- `tests/Feature/DatasetVariableMatchTest.php`: the endpoint, limits, 404s,
  partner scope, four datasets, the veto wiring.
