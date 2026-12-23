# Dataset waves

A longitudinal population study is published as several GWDM records: one for the
study and one for each wave or sub-study. This page covers how a study's waves are
found.

## The relationship

A wave names its study in `linkage.datasetLinkage.waveOf` (GWDM 2.3+), by the
study's Gateway `pid`. The study keeps no list of its waves. Its waves are worked
out from the records that point at it.

`waveOf` is a list. A wave belongs to one study today (PRUK 1.0.0 allows one), but
the list leaves room for more without a schema change. `population.wave` says
which wave a record is: `waveId` and `waveType` (`Contact wave` or `Sub-study`),
which are required, and optionally `waveNumber` and `label`.

## Indexing

`waveOfStudyPids()` on the GWDM handlers reads a record's study pids: the
non-blank, distinct pids in `waveOf`. Entries with only a title or url are left
out, because they can't be matched to a study. The base handler returns none,
since GWDM versions before 2.3 have no `waveOf`.

Both indexing and the endpoint read `waveOf` from the **stored metadata**, as
the custodian submitted it. They never read the copy that
`getReconstructedMetadataEnvelope()` rebuilds from the linkage tables when
`applySupplementary` is on, and both pass `applySupplementary: false`. Linkage
extraction runs on a queue and resolves entries by url, or even by title, so
reading its rows would make the answer depend on timing. An entry with only a
url or title is therefore never matched, even after extraction has resolved it.
This also saves the linkage queries on every indexed document and every listed
wave. Nothing else that is indexed reads `linkage`, so other indexed fields are
unchanged.

`Gwdm23Handler::toSearchableFields()` indexes those pids under
`WaveIndex::FIELD` (`waveOfPids`). That's a faceted `string[]` field in the
`datasets` collection, defined by `WaveIndex::schemaFields()`, so search can
filter on a study's pid and count waves per study. Earlier GWDM versions get no
such field.

Every document also carries `WaveIndex::IS_WAVE` (`isWave`), a faceted `bool`
from the handlers' `isWave()`. A GWDM 2.3 record is a wave if it has any
`waveOf` entry, valid or not, so a wave that names its study only by url or
title is still a wave even though it can't be matched to one. Anything else,
including every record before GWDM 2.3, is not a wave, which is what makes it a
study. The base handler emits the field for every version, so filtering on
`isWave:=false` finds older records too.

Adding these fields to a live collection needs `php artisan typesense:reindex
datasets`. Until then, documents carry the fields but they can't be filtered or
faceted on. Search must not facet on `isWave` before that reindex has run: a
facet on a field the live collection lacks fails the whole search.

## `GET /api/v2/datasets/{id}/waves`

Returns the waves and sub-studies of a study:

```json
{
  "message": "success",
  "data": [{
    "id": 12,
    "pid": "…",
    "title": "Northshore Life Course Study — Wave 1",
    "wave": { "id": "wave-1", "type": "Contact wave", "number": 1, "label": "Wave 1 baseline" },
    "start_date": "2000-03-01",
    "end_date": "2003-06-30"
  }]
}
```

- `404` when the study doesn't exist, isn't active, or the caller's partner
  context can't read it. This is the same rule as `GET /api/v2/datasets/{id}`.
- An empty list for a dataset with no waves, which covers every non-PRUK dataset.
- Numbered waves come first by number, then unnumbered ones (sub-studies) by
  start date, then by pid, so the order never changes between requests.

`DatasetWaves::forStudy()` does the work:

1. `WaveIndex::datasetIdsNamingStudy()` finds candidate waves. It holds every
   Typesense detail: the collection, the filter syntax, 250 hits per page with
   paging until every hit is read, and the shape of the hits.
2. MySQL decides. Candidates are loaded through `Dataset`, kept only if active
   and readable in the caller's partner context, and kept only if
   `waveOfStudyPids()` on their current metadata still names the study. The
   index can lag behind the database, so a wave that was archived or re-pointed
   since it was indexed is left out.
3. Each wave's fields come from its latest version's stored metadata.

The request makes the same number of queries however many waves a study has.
Candidates are loaded in one query with their latest version, and no wave
causes further queries.

`DatasetWaves` doesn't know about Typesense. Finding candidates some other
way would mean changing `WaveIndex` only.

The response is the same whether the study is shown through its own partner's
portal or on the Gateway with that partner's `RenderSchema<Partner>` flag on.

## Studies and waves in search

Dataset search (`POST /api/v2/search/aggregation`, `type: datasets`) facets
and filters on `isWave`, through `config/typesense.php`'s `facet_map` and
`filterable_map`. That's what a Studies tab and a Waves tab need:

- `filters.dataset.isWave: ["false"]` returns studies, including every record
  from before GWDM 2.3, and `["true"]` returns waves.
- `aggregations.isWave.buckets` counts both, `{"key": "false", ...}` and
  `{"key": "true", ...}`, for the query and the other filters. With the
  `isWave` filter set, the counts still cover both kinds, because search works
  out a filtered field's facet with every filter except its own.
- Without the filter, search returns studies and waves together, as before.

The facet is added to every dataset search, so the main Gateway's responses
gain an `isWave` aggregation too. gateway-web builds its filter panel from its
own filter list and only looks aggregations up by name, so nothing shows.

Deploy this only after `typesense:reindex datasets` has added `isWave` to the
live collection. Faceting on a field the collection lacks fails every dataset
search.

## Not covered yet

- Wave counts on search result cards, which would use a facet on `waveOfPids`.
- Matching waves that name their study by a custodian's own identifier instead
  of the Gateway pid.
