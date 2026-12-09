<?php

namespace App\Models;

use App\Context\PartnerContext;
use App\Http\Traits\DatasetFetch;
use App\Models\Base\BaseTypesenseModel;
use App\Models\Traits\SortManager;
use App\Models\Traits\EntityCounter;
use App\Observers\PublicationObserver;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * @OA\Schema(
 *   schema="Publication",
 *   description="A research publication linked to one or more datasets in the Gateway",
 *   @OA\Property(property="id", type="integer", example=33),
 *   @OA\Property(property="paper_title", type="string", example="Genomic risk factors for COVID-19 severity"),
 *   @OA\Property(property="authors", type="string", nullable=true, example="Smith J, Jones A"),
 *   @OA\Property(property="year_of_publication", type="integer", nullable=true, example=2023),
 *   @OA\Property(property="paper_doi", type="string", nullable=true, example="10.1000/xyz123"),
 *   @OA\Property(property="publication_type", type="string", nullable=true),
 *   @OA\Property(property="journal_name", type="string", nullable=true, example="Nature Medicine"),
 *   @OA\Property(property="abstract", type="string", nullable=true),
 *   @OA\Property(property="url", type="string", format="uri", nullable=true),
 *   @OA\Property(property="owner_id", type="integer", nullable=true),
 *   @OA\Property(property="team_id", type="integer", nullable=true),
 *   @OA\Property(property="first_publication_date", type="string", format="date", nullable=true, example="2023-03-15"),
 *   @OA\Property(
 *     property="status",
 *     type="string",
 *     enum={"ACTIVE","DRAFT","ARCHIVED"},
 *     example="ACTIVE"
 *   ),
 *   @OA\Property(property="partner_context", type="string", example="HDRUK"),
 *   @OA\Property(property="created_at", type="string", format="date-time", example="2024-01-15T10:30:00Z"),
 *   @OA\Property(property="updated_at", type="string", format="date-time", example="2024-06-01T08:00:00Z"),
 * )
 */
#[ObservedBy([PublicationObserver::class])]
class Publication extends BaseTypesenseModel
{
    use HasFactory;
    use SoftDeletes;
    use Prunable;
    use DatasetFetch;
    use SortManager;
    use EntityCounter;
    public const STATUS_ACTIVE = 'ACTIVE';
    public const STATUS_DRAFT = 'DRAFT';
    public const STATUS_ARCHIVED = 'ARCHIVED';


    /**
     * The table associated with this model.
     *
     * @var string
     */
    protected $table = 'publications';

    public $timestamps = true;

    protected $fillable = [
        'paper_title',
        'authors',
        'year_of_publication',
        'paper_doi',
        'publication_type',
        'publication_type_mk1',
        'journal_name',
        'abstract',
        'url',
        'owner_id',
        'team_id',
        'status',
        'first_publication_date',
        'partner_context',
    ];

    protected static array $sortableColumns = [
        'updated_at',
        'paper_title',
        'year_of_publication',
        'first_publication_date',
    ];

    protected static array $countableColumns = [
        'status',
    ];

    // Accessor for all datasets associated with this object
    public function getAllDatasetsAttribute()
    {
        return $this->getDatasetsViaDatasetVersion(
            new PublicationHasDatasetVersion(),
            'publication_id'
        );
    }

    /**
     * Retrieve versions associated with this publication.
     */
    public function versions(): BelongsToMany
    {
        return $this->belongsToMany(
            DatasetVersion::class,
            'publication_has_dataset_version',
            'publication_id',
            'dataset_version_id'
        )
        ->withPivot('link_type')
        ->whereNull('publication_has_dataset_version.deleted_at')
        ->whereIn(
            'dataset_versions.dataset_id',
            Dataset::where('status', 'ACTIVE')->select('id')
        );
    }

    /**
     * The tools that belong to a publication.
     */
    public function tools(): BelongsToMany
    {
        return $this->belongsToMany(
            Tool::class,
            'publication_has_tools'
        )
        ->whereNull('publication_has_tools.deleted_at')
        ->where('tools.status', 'ACTIVE');
    }

    /**
     * The durs associated to a publication
     */
    public function durs(): BelongsToMany
    {
        return $this->belongsToMany(
            Dur::class,
            'dur_has_publications'
        )
        ->withPivot('dur_id', 'publication_id', 'user_id', 'application_id', 'reason', 'created_at', 'updated_at')
        ->whereNull('dur_has_publications.deleted_at')
        ->where('dur.status', 'ACTIVE');
    }

    public function collections(): BelongsToMany
    {
        return $this->belongsToMany(
            Collection::class,
            'collection_has_publications',
            'publication_id',
            'collection_id'
        )
        ->whereNull('collection_has_publications.deleted_at')
        ->where('collections.status', 'ACTIVE');
    }

    public function keywords(): BelongsToMany
    {
        return $this->belongsToMany(
            Keyword::class,
            'publication_has_keywords'
        );
    }

    public function shouldBeSearchable(): bool
    {
        return $this->status === self::STATUS_ACTIVE && $this->deleted_at === null;
    }

    /**
     * Query-level mirror of shouldBeSearchable(), for callers that need a
     * count/filter of indexable rows rather than a per-instance check (e.g.
     * AdminSearchController's eligibleCount). SoftDeletes' own global scope
     * already excludes deleted_at, so only the status check is needed here.
     */
    public function scopeIndexEligible(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_ACTIVE);
    }

    public function makeAllSearchableUsing(Builder $query): Builder
    {
        return $query->with('versions');
    }

    // publication_type is a
    // comma-delimited string column; empty segments display as
    // "Research articles" rather than being dropped.
    private function facetPublicationTypes(): array
    {
        $types = array_map(
            fn ($type) => $type === '' ? 'Research articles' : $type,
            explode(',', $this->publication_type ?? '')
        );

        return array_values(array_unique($types));
    }

    private function facetDatasetTitles(): array
    {
        return $this->versions
            ->pluck('title')
            ->filter(fn ($title) => is_string($title) && $title !== '')
            ->unique()
            ->values()
            ->all();
    }

    // Database link_type is USING/ABOUT/UNKNOWN; the FE displays these
    // translated labels rather than the raw enum.
    private const LINK_TYPE_LABELS = [
        'USING'   => 'Using a dataset',
        'ABOUT'   => 'About a dataset',
        'UNKNOWN' => 'Unknown',
    ];

    private function facetDatasetLinkTypes(): array
    {
        return $this->versions
            ->map(fn ($version) => self::LINK_TYPE_LABELS[$version->getAttribute('pivot')?->getAttribute('link_type')] ?? 'Unknown')
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Restrict to publications visible in the given partner context.
     * See PartnerContext::readableContextsFor() for the HDRUK flag rules;
     * other contexts are isolated. A null context applies no restriction.
     */
    public function scopeForPartnerContext(Builder $query, ?string $partnerContext): Builder
    {
        $readable = $partnerContext ? PartnerContext::readableContextsFor($partnerContext) : null;

        return $query->when(
            $readable !== null,
            fn ($q) => $q->whereIn('partner_context', $readable)
        );
    }

    public function toSearchableArray(): array
    {
        return [
            'id'               => (string) $this->id,
            'paper_title'      => $this->paper_title ?? '',
            'authors'          => $this->authors ?? '',
            'paper_doi'        => $this->paper_doi ?? '',
            'publication_type' => $this->publication_type ?? '',
            'journal_name'     => $this->journal_name ?? '',
            'abstract'         => $this->abstract ?? '',
            'publicationType'  => $this->facetPublicationTypes(),
            'datasetTitles'    => $this->facetDatasetTitles(),
            'datasetLinkTypes' => $this->facetDatasetLinkTypes(),
            'status'           => $this->status,
            'partnerContext'   => $this->partner_context ?? config('partners.default'),
        ];
    }

    public function typesenseSearchParameters(): array
    {
        return [
            'query_by'         => 'paper_title,authors,paper_doi,publication_type,journal_name,abstract',
            'query_by_weights' => '5,1,4,1,3,2',
        ];
    }

    public function typesenseCollectionSchema(): array
    {
        return [
            'name' => $this->searchableAs(),
            'fields' => [
                [ 'name' => 'id',               'type' => 'string' ],
                [ 'name' => 'paper_title',      'type' => 'string', 'infix' => true ],
                [ 'name' => 'authors',          'type' => 'string', 'infix' => true ],
                [ 'name' => 'paper_doi',        'type' => 'string', 'optional' => true ],
                [ 'name' => 'publication_type', 'type' => 'string', 'optional' => true ],
                [ 'name' => 'journal_name',     'type' => 'string', 'infix' => true ],
                [ 'name' => 'abstract',         'type' => 'string', 'infix' => true, 'optional' => true ],
                [ 'name' => 'publicationType',  'type' => 'string[]', 'facet' => true, 'optional' => true ],
                [ 'name' => 'datasetTitles',    'type' => 'string[]', 'facet' => true, 'optional' => true ],
                [ 'name' => 'datasetLinkTypes', 'type' => 'string[]', 'facet' => true, 'optional' => true ],
                [ 'name' => 'status',           'type' => 'string', ],
                [ 'name' => 'partnerContext',   'type' => 'string', 'optional' => true, ],
            ],
        ];
    }
}
