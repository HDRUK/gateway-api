<?php

namespace App\Models;

use App\Enums\DatasetOrigin;
use App\Models\Base\BaseTypesenseModel;
use App\Observers\DatasetVersionObserver;
use App\Partners\PartnerExtensions;
use App\Services\DatasetService;
use App\Services\Gwdm\GwdmHandlerFactory;
use App\Services\Search\WaveIndex;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * @OA\Schema(
 *   schema="DatasetVersion",
 *   description="A versioned snapshot of dataset metadata in GWDM format",
 *
 *   @OA\Property(property="id", type="integer", example=101),
 *   @OA\Property(property="dataset_id", type="integer", example=1),
 *   @OA\Property(property="version", type="integer", example=3),
 *   @OA\Property(property="title", type="string", nullable=true, example="UK Biobank"),
 *   @OA\Property(property="short_title", type="string", nullable=true, example="UKB"),
 *   @OA\Property(
 *     property="metadata",
 *     type="object",
 *     nullable=true,
 *     description="Full GWDM-format metadata document for this version"
 *   ),
 *   @OA\Property(
 *     property="patch",
 *     type="array",
 *     nullable=true,
 *     description="RFC 6902 JSON Patch array used to reconstruct this version from the previous snapshot. Null for full snapshots (v1 and every 10th version).",
 *
 *     @OA\Items(type="object")
 *   ),
 *
 *   @OA\Property(property="created_at", type="string", format="date-time", example="2024-01-15T10:30:00Z"),
 *   @OA\Property(property="updated_at", type="string", format="date-time", example="2024-06-01T08:00:00Z"),
 * )
 */
#[ObservedBy(DatasetVersionObserver::class)]
class DatasetVersion extends BaseTypesenseModel
{
    use HasFactory;
    use Prunable;
    use SoftDeletes;

    /**
     * Table associated with this model
     *
     * @var string
     */
    protected $table = 'dataset_versions';

    protected $casts = [
        'metadata' => 'array',
        'patch' => 'array',
        'user_id' => 'integer',
        'origin' => DatasetOrigin::class,
    ];

    protected $hidden = [
        'user_id',
        'origin',
    ];

    /**
     * Indicates if the model should be timestamped
     *
     * @var bool
     */
    public $timestamps = true;

    protected $fillable = [
        'dataset_id',
        'metadata',
        'patch',
        'version',
        // title and short_title are no longer GENERATED columns (see migration
        // 2026_03_11_133601); they must be populated explicitly by the service layer
        // from the reconstructed GWDM metadata at write time.
        'title',
        'short_title',
        // Queryable GWDM schema version for this row (see migration
        // 2026_06_17_000001). Replaces reading from metadata->gwdmVersion, which
        // is absent on delta rows and unindexed on all rows.
        'gwdm_version',
        'source_schema_model',
        'source_schema_version',
        'active_date',
        'user_id',
        'origin',
    ];

    /**
     * Get and Set the metadata.
     */
    public function metadata(): Attribute
    {
        return Attribute::make(
            get: function ($value) {
                $response = json_decode($value, true);
                if (is_string($response)) {
                    $response = json_decode($response, true);
                }

                return $response;
            },
            set: fn ($value) => is_array($value) ? json_encode($value) : $value,
        );
    }

    /**
     * The document as submitted in its source schema. Some writes store the
     * whole form envelope ({schemaModel, schemaVersion, metadata}) as the
     * original, so it is unwrapped.
     */
    public static function submittedMetadata(array $envelope): array
    {
        $original = (array) ($envelope['original_metadata'] ?? []);
        if (isset($original['schemaModel'], $original['metadata'])) {
            $original = (array) $original['metadata'];
        }

        return $original;
    }

    /**
     * Accessor for the metadata field to convert json string to
     * php array for inclusion in json response object. Weirdly
     * the $casts of metadata to array _was_ failing. Possibly due
     * to the encoding of the string being added to the db field.
     * Needs further investigation as this is just a workaround.
     *
     * @param  $value  The original value prior to pre-processing
     * @return array The json metadata string as an array
     */
    // public function getMetadataAttribute($value): array
    // {
    //     // If the value is already an array, return it directly
    //     if (is_array($value)) {
    //         return $value;
    //     }

    //     // Decode the value if it's a JSON string
    //     $decodedValue = json_decode($value, true);

    //     // If the value is still a JSON string after decoding, decode it again
    //     if (is_string($decodedValue)) {
    //         return json_decode($decodedValue, true);
    //     }

    //     return $decodedValue;
    // }

    /**
     * Scope a query to filter on metadata summary title
     */
    public function scopeFilterTitle(Builder $query, string $filterTitle): Builder
    {
        return $query->where('title', 'LIKE', "%{$filterTitle}%");
    }

    /**
     *  Named entities that belong to the dataset version.
     */
    public function namedEntities(): BelongsToMany
    {
        return $this->belongsToMany(NamedEntities::class, 'dataset_version_has_named_entities');
    }

    /**
     *  Spatial coverage that belong to the dataset version.
     */
    public function spatialCoverage(): BelongsToMany
    {
        return $this->belongsToMany(SpatialCoverage::class, 'dataset_version_has_spatial_coverage');
    }

    /**
     * The tools that belong to the dataset version.
     */
    public function tools(): BelongsToMany
    {
        return $this->belongsToMany(Tool::class, 'dataset_version_has_tool', 'dataset_version_id', 'tool_id');
    }

    /**
     * The durs that belong to the dataset version.
     */
    public function durHasDatasetVersions(): HasMany
    {
        return $this->hasMany(DurHasDatasetVersion::class);
    }

    /**
     * The publications that belong to the dataset version.
     */
    public function publicationHasDatasetVersions(): HasMany
    {
        return $this->hasMany(PublicationHasDatasetVersion::class);
    }

    /**
     * The collections that belong to the dataset version.
     */
    public function collections(): HasMany
    {
        return $this->hasMany(CollectionHasDatasetVersion::class);
    }

    /**
     * The durs that belong to the dataset version.
     */
    public function durs(): HasMany
    {
        return $this->hasMany(DurHasDatasetVersion::class);
    }

    /**
     * The durs that belong to the dataset version.
     */
    public function publications(): HasMany
    {
        return $this->hasMany(PublicationHasDatasetVersion::class);
    }

    /**
     * The dataset versions that belong to the dataset version.
     */
    public function linkedDatasetVersions(): BelongsToMany
    {
        return $this->belongsToMany(
            DatasetVersion::class,
            'dataset_version_has_dataset_version',
            'dataset_version_source_id',
            'dataset_version_target_id'
        )->withPivot(
            'dataset_version_source_id',
            'dataset_version_target_id',
            'linkage_type',
            'direct_linkage',
            'description'
        );
    }

    /**
     * The reduced dataset versions that belong to the dataset version, the above linkedDatasetVersions
     * is used in a few places, if in infuture we discover that we only ever need to use the below instead,
     * we can easily switch. - Jamie B
     */
    public function reducedLinkedDatasetVersions(): BelongsToMany
    {
        return $this->belongsToMany(
            DatasetVersion::class,
            'dataset_version_has_dataset_version',
            'dataset_version_source_id',
            'dataset_version_target_id'
        )->withPivot(
            'dataset_version_source_id',
            'dataset_version_target_id',
            'linkage_type',
        )->selectRaw('dataset_versions.id, dataset_versions.dataset_id, title, short_title as shortTitle');
    }

    /** @return BelongsTo<Dataset, $this> */
    public function dataset(): BelongsTo
    {
        // partner_context is indexed (toSearchableArray); without it, a version
        // synced on save would be indexed as HDRUK whatever its real context.
        return $this->belongsTo(Dataset::class, 'dataset_id', 'id')
            ->where('status', 'ACTIVE')
            ->select(['id', 'status', 'is_cohort_discovery', 'team_id', 'partner_context']);
    }

    /** @return BelongsTo<User, $this> */
    public function savedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function linkedCollections(): BelongsToMany
    {
        return $this->belongsToMany(
            Collection::class,
            'collection_has_dataset_version',
            'dataset_version_id',
            'collection_id'
        )
        ->whereNull('collection_has_dataset_version.deleted_at')
        ->where('collections.status', 'ACTIVE')
        ->select(['collections.id', 'collections.name']);
    }

    public function linkedDurs(): BelongsToMany
    {
        return $this->belongsToMany(
            Dur::class,
            'dur_has_dataset_version',
            'dataset_version_id',
            'dur_id'
        )
        ->whereNull('dur_has_dataset_version.deleted_at')
        ->where('dur.status', 'ACTIVE')
        ->select(['dur.id', 'dur.project_title']);
    }

    public function shouldBeSearchable(): bool
    {
        if ($this->deleted_at !== null) {
            return false;
        }

        // Only the latest (highest version number) non-deleted version per dataset
        // is indexed — this ensures one Typesense document per dataset with no duplicates.
        $latestId = static::where('dataset_id', $this->dataset_id)
            ->whereNull('deleted_at')
            ->orderByDesc('version')
            ->value('id');

        if ($this->id !== $latestId) {
            return false;
        }

        // GWDM 2.3+ records can be case studies rather than datasets; those
        // stay out of the dataset index. Earlier versions have no record type,
        // so their envelope isn't reconstructed just to check it.
        $handler = app(GwdmHandlerFactory::class)->resolve($this->gwdm_version ?? '2.0');
        if ($handler->hasRecordTypes()) {
            $envelope = app(DatasetService::class)->getReconstructedMetadataEnvelope(
                $this->dataset_id,
                $this->version,
                false,
                $this,
            );

            if (! $handler->isDatasetRecord($envelope)) {
                return false;
            }
        }

        // The dataset() relationship already scopes to status=ACTIVE,
        // so null here means the parent is deleted, draft, or archived.
        // A null team means the owning team is soft-deleted.
        if ($this->relationLoaded('dataset')) {
            return $this->dataset?->team !== null;
        }

        return Dataset::where('id', $this->dataset_id)
            ->where('status', 'ACTIVE')
            ->whereHas('team')
            ->exists();
    }

    /**
     * Query-level mirror of shouldBeSearchable(), for callers that need a
     * count/filter of indexable rows rather than a per-instance check (e.g.
     * AdminSearchController's eligibleCount). SoftDeletes' own global scope
     * already excludes deleted_at.
     *
     * "Latest non-deleted version per dataset" is expressed as a correlated
     * subquery rather than a PHP-level loop so this stays a single query
     * regardless of table size. Assumes `version` is unique per dataset_id
     * (true by construction — see the version-increment logic on write),
     * so "highest version among non-deleted siblings" is equivalent to
     * shouldBeSearchable()'s "highest-version id among non-deleted siblings".
     */
    public function scopeIndexEligible(Builder $query): Builder
    {
        return $query
            ->whereRaw('version = (
                select max(dv2.version) from dataset_versions as dv2
                where dv2.dataset_id = dataset_versions.dataset_id
                and dv2.deleted_at is null
            )')
            ->whereHas('dataset.team');
    }

    public function toSearchableArray(): array
    {
        $envelope = app(DatasetService::class)->getReconstructedMetadataEnvelope(
            $this->dataset_id,
            $this->version,
            false,
            $this,
            applySupplementary: false,
        );

        // All metadata-derived searchable fields (including version-specific ones
        // like sampleAvailability) come from the handler, fed the *reconstructed*
        // envelope — delta rows carry no full metadata, so reading $this->metadata
        // here would index empty documents for any dataset on a delta version.
        $fields = app(GwdmHandlerFactory::class)
            ->resolve($envelope['gwdmVersion'] ?? $this->gwdm_version ?? '2.0')
            ->toSearchableFields($envelope);

        // The record's partner's own fields, if its partner has an extension.
        $partnerFields = app(PartnerExtensions::class)
            ->for($this->dataset?->partner_context)
            ?->searchValues($envelope) ?? [];

        // Only DB columns and Eloquent relationships (not visible to the handler,
        // which sees only the envelope) are merged in here.
        return array_merge($fields, $partnerFields, [
            'id'                 => (string) $this->id,
            'dataset_id'         => (string) $this->dataset_id,
            'title'              => $this->title ?? '',
            'shortTitle'         => $this->short_title ?? '',
            'geographicLocation' => $this->spatialCoverage->pluck('region')->all(),
            'partnerContext'      => $this->dataset?->partner_context ?? 'HDRUK',
            'isCohortDiscovery'  => (bool) ($this->dataset?->is_cohort_discovery ?? false),
            // Owning team wins over the free-text metadata publisher name.
            'publisherName'      => $this->dataset?->team?->name ?? '',
            'dataProviderColl'   => $this->dataset?->team?->dataProviderColls?->pluck('name')->all() ?? [],
            'collectionNames'    => $this->relationLoaded('linkedCollections')
                ? $this->linkedCollections->pluck('name')->filter()->values()->all()
                : [],
            'dataUseTitles'      => $this->relationLoaded('linkedDurs')
                ? $this->linkedDurs->pluck('project_title')->filter()->values()->all()
                : [],
        ]);
    }

    /**
     * @param  Builder<DatasetVersion>  $query
     * @return Builder<DatasetVersion>
     */
    public function makeAllSearchableUsing(Builder $query): Builder
    {
        // Pre-filter to indexable rows at the DB level (single correlated
        // subquery) instead of pulling every historical version through the
        // chunk and eager-loads only to be discarded by shouldBeSearchable()'s
        // per-row query. See scopeIndexEligible() for the equivalence.
        return $query->indexEligible()->with([
            'spatialCoverage',
            // Override the default dataset() select to include team_id so the
            // nested team.dataProviderColls load can resolve.
            'dataset' => fn ($q) => $q->select(['id', 'status', 'is_cohort_discovery', 'team_id', 'partner_context'])
                ->with('team.dataProviderColls:id,name'),
            'linkedCollections',
            'linkedDurs',
        ]);
    }

    public function typesenseSearchParameters(): array
    {
        return [
            'query_by' => 'title,shortTitle,abstract,description,keywords,publisherName,structuralTableNames,structuralColumnNames,structuralColumnDescriptions',
            'query_by_weights' => '5,4,3,3,2,2,1,1,1',
            // Restores the highlighted-snippet behaviour the old Elasticsearch
            // search provided. Tags match ResultCard.styles.ts's `> em` CSS rule
            // in the frontend - changing these requires a paired FE change.
            'highlight_fields' => 'abstract,description',
            'highlight_start_tag' => '<em>',
            'highlight_end_tag' => '</em>',
            // Whole field, highlighted. Without this Typesense cuts any field
            // over 30 tokens to 4 tokens either side of the match, leaving
            // the card a few words of its abstract.
            'highlight_full_fields' => 'abstract,description',
            // Explicit rather than relying on the Typesense default so
            // "tumor" continues to match "tumour" per GAT ticket acceptance
            // criteria even if that default ever changes upstream.
            'num_typos' => 2,
        ];
    }

    public function typesenseCollectionSchema(): array
    {
        return [
            'name' => $this->searchableAs(),
            'fields' => [
                ['name' => 'id',                           'type' => 'string'],
                ['name' => 'dataset_id',                   'type' => 'string'],
                ['name' => 'title',                        'type' => 'string',   'infix' => true, 'optional' => true],
                ['name' => 'shortTitle',                   'type' => 'string',   'infix' => true, 'optional' => true],
                ['name' => 'abstract',                     'type' => 'string',   'optional' => true],
                ['name' => 'description',                  'type' => 'string',   'optional' => true],
                ['name' => 'keywords',                     'type' => 'string[]', 'facet' => true, 'optional' => true],
                ['name' => 'publisherName',                'type' => 'string',   'facet' => true, 'optional' => true],
                ['name' => 'dataType',                     'type' => 'string[]', 'facet' => true, 'optional' => true],
                ['name' => 'dataSubType',                  'type' => 'string[]', 'facet' => true, 'optional' => true],
                ['name' => 'populationSize',               'type' => 'int64',    'optional' => true],
                ['name' => 'geographicLocation',           'type' => 'string[]', 'facet' => true, 'optional' => true],
                ['name' => 'datasetDOI',                   'type' => 'string',   'optional' => true],
                ['name' => 'formatAndStandards',           'type' => 'string[]', 'facet' => true, 'optional' => true],
                ['name' => 'accessService',                'type' => 'string',   'facet' => true, 'optional' => true],
                ['name' => 'containsBioSamples',           'type' => 'bool',     'facet' => true, 'optional' => true],
                ['name' => 'sampleAvailability',           'type' => 'string[]', 'facet' => true, 'optional' => true],
                ['name' => 'isCohortDiscovery',             'type' => 'bool',     'facet' => true, 'optional' => true],
                ['name' => 'dataProviderColl',              'type' => 'string[]', 'facet' => true, 'optional' => true],
                ['name' => 'collectionNames',              'type' => 'string[]', 'facet' => true, 'optional' => true],
                ['name' => 'dataUseTitles',                'type' => 'string[]', 'facet' => true, 'optional' => true],
                // Filterable so a partner's own page can scope to its records; the
                // partner scope is ANDed on top, so it can't widen what a caller reads.
                ['name' => 'partnerContext',                'type' => 'string',   'optional' => true],
                ['name' => 'startDate',                    'type' => 'int64',    'optional' => true],
                ['name' => 'endDate',                      'type' => 'int64',    'optional' => true],
                // Year-level facets for the FE date-range year picker. Stored
                // separately from the int64 timestamps (used for range filtering)
                // because Typesense can't facet arbitrary timestamps into year
                // buckets — the FE needs discrete year keys, not raw unix values.
                ['name' => 'startYear',                    'type' => 'int32',    'facet' => true, 'optional' => true],
                ['name' => 'endYear',                      'type' => 'int32',    'facet' => true, 'optional' => true],
                ['name' => 'structuralTableNames',         'type' => 'string[]', 'optional' => true],
                ['name' => 'structuralColumnNames',        'type' => 'string[]', 'optional' => true],
                ['name' => 'structuralColumnDescriptions', 'type' => 'string[]', 'optional' => true],
                // Advanced search fields. The typical age range is split into
                // bounds so a search can ask for ranges that overlap its own.
                ['name' => 'ageRangeMin',                  'type' => 'int32',    'optional' => true],
                ['name' => 'ageRangeMax',                  'type' => 'int32',    'optional' => true],
                ['name' => 'deliveryLeadTime',             'type' => 'string',   'facet' => true, 'optional' => true],
                // GWDM 2.3 population section; empty for earlier versions.
                ['name' => 'waveType',                     'type' => 'string',   'facet' => true, 'optional' => true],
                ['name' => 'recruitmentStatus',            'type' => 'string',   'facet' => true, 'optional' => true],
                ['name' => 'followUpFrequency',            'type' => 'string',   'facet' => true, 'optional' => true],
                ['name' => 'isLongitudinal',               'type' => 'bool',     'facet' => true, 'optional' => true],
                ['name' => 'isFamilyBased',                'type' => 'bool',     'facet' => true, 'optional' => true],
                ...WaveIndex::schemaFields(),
                // Each partner extension's own fields (App\Partners); empty for
                // records from other partners.
                ...app(PartnerExtensions::class)->searchFields(),
            ],
        ];
    }
}
