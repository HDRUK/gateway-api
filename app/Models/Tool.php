<?php

namespace App\Models;

use App\Context\PartnerContext;
use App\Http\Traits\DatasetFetch;
use App\Models\Traits\EntityCounter;
use App\Models\Traits\SortManager;
use App\Observers\ToolObserver;
use App\Models\Base\BaseTypesenseModel;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Notifications\Notifiable;

/**
 * @OA\Schema(
 *   schema="Tool",
 *   description="A software tool or model associated with datasets in the Gateway",
 *   @OA\Property(property="id", type="integer", example=55),
 *   @OA\Property(property="name", type="string", example="My Analysis Tool"),
 *   @OA\Property(property="url", type="string", format="uri", nullable=true, example="https://github.com/org/tool"),
 *   @OA\Property(property="description", type="string", nullable=true),
 *   @OA\Property(property="results_insights", type="string", nullable=true),
 *   @OA\Property(property="license", type="integer", nullable=true, description="Foreign key to licenses table"),
 *   @OA\Property(property="tech_stack", type="string", nullable=true),
 *   @OA\Property(property="category_id", type="integer", nullable=true),
 *   @OA\Property(property="user_id", type="integer", nullable=true),
 *   @OA\Property(property="enabled", type="boolean", example=true),
 *   @OA\Property(property="associated_authors", type="string", nullable=true),
 *   @OA\Property(property="contact_address", type="string", nullable=true),
 *   @OA\Property(property="any_dataset", type="boolean", example=false),
 *   @OA\Property(
 *     property="status",
 *     type="string",
 *     enum={"ACTIVE","DRAFT","ARCHIVED"},
 *     example="ACTIVE"
 *   ),
 *   @OA\Property(property="team_id", type="integer", nullable=true),
 *   @OA\Property(property="partner_context", type="string", example="HDRUK"),
 *   @OA\Property(property="created_at", type="string", format="date-time", example="2024-01-15T10:30:00Z"),
 *   @OA\Property(property="updated_at", type="string", format="date-time", example="2024-06-01T08:00:00Z"),
 * )
 */
#[ObservedBy([ToolObserver::class])]
class Tool extends BaseTypesenseModel
{
    use HasFactory;
    use Notifiable;
    use SoftDeletes;
    use Prunable;
    use DatasetFetch;
    use SortManager;
    use EntityCounter;

    public const STATUS_ACTIVE = 'ACTIVE';
    public const STATUS_DRAFT = 'DRAFT';
    public const STATUS_ARCHIVED = 'ARCHIVED';

    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = 'tools';

    /**
     * Indicates if the model should be timestamped
     *
     * @var bool
     */
    public $timestamps = true;

    protected $fillable = [
        'name',
        'url',
        'description',
        'results_insights',
        'license',
        'tech_stack',
        'category_id',
        'user_id',
        'enabled',
        'associated_authors',
        'contact_address',
        'any_dataset',
        'status',
        'team_id',
        'partner_context',
    ];

    /**
     * Specifically requests that Laravel casts the tiny ints as boolean
     */
    protected $casts = [
        'enabled' => 'boolean',
        'any_dataset' => 'boolean',
    ];

    protected static array $sortableColumns = [
        'created_at',
        'updated_at',
        'name',
    ];

    protected static array $countableColumns = [
        'status',
    ];

    // Accessor for all datasets associated with this object
    public function getAllDatasetsAttribute()
    {
        return $this->getDatasetsViaDatasetVersion(
            new DatasetVersionHasTool(),
            'tool_id'
        );
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->select(['id', 'firstname', 'lastname']);
    }

    public function tag(): BelongsToMany
    {
        return $this->belongsToMany(Tag::class, 'tool_has_tags')->whereNull('tool_has_tags.deleted_at')->withPivot('tool_id', 'tag_id', 'created_at', 'updated_at', 'deleted_at');
    }

    public function review()
    {
        return $this->hasMany(Review::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class, 'category_id', 'id');
    }

    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    public function programmingLanguages(): BelongsToMany
    {
        return $this->belongsToMany(ProgrammingLanguage::class, 'tool_has_programming_language')->whereNull('tool_has_programming_language.deleted_at');
    }

    public function programmingPackages(): BelongsToMany
    {
        return $this->belongsToMany(ProgrammingPackage::class, 'tool_has_programming_package')->whereNull('tool_has_programming_package.deleted_at');
    }

    public function typeCategory(): BelongsToMany
    {
        return $this->belongsToMany(TypeCategory::class, 'tool_has_type_category')->whereNull('tool_has_type_category.deleted_at');
        ;
    }

    public function publications(): BelongsToMany
    {
        return $this->belongsToMany(
            Publication::class,
            'publication_has_tools'
        )
        ->withPivot('deleted_at')
        ->whereNull('publication_has_tools.deleted_at')
        ->where('publications.status', 'ACTIVE');
    }

    public function license(): BelongsTo
    {
        return $this->belongsTo(License::class, 'license', 'id');
    }

    public function durs(): BelongsToMany
    {
        return $this->belongsToMany(
            Dur::class,
            'dur_has_tools'
        )
        ->withPivot('deleted_at')
        ->whereNull('dur_has_tools.deleted_at')
        ->where('dur.status', 'ACTIVE');
    }

    public function collections(): BelongsToMany
    {
        return $this->belongsToMany(
            Collection::class,
            'collection_has_tools'
        )
        ->whereNull('collection_has_tools.deleted_at')
        ->where('collections.status', 'ACTIVE');
    }

    /**
     * Retrieve versions associated with this tool
     */
    public function versions(): BelongsToMany
    {
        return $this->belongsToMany(
            DatasetVersion::class,
            'dataset_version_has_tool',
            'tool_id',
            'dataset_version_id'
        )
        ->whereNull('dataset_version_has_tool.deleted_at')
        ->whereIn(
            'dataset_versions.dataset_id',
            Dataset::where('status', 'ACTIVE')->select('id')
        );
    }

    public function datasetVersions()
    {
        return $this->hasMany(
            DatasetVersionHasTool::class,
            'tool_id'
        )
        ->whereNull('dataset_version_has_tool.deleted_at')
        ->whereIn(
            'dataset_versions.dataset_id',
            Dataset::where('status', 'ACTIVE')->select('id')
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
    /**
     * Restrict to tools visible in the given partner context.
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

    public function scopeIndexEligible(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_ACTIVE);
    }

    public function makeAllSearchableUsing(Builder $query): Builder
    {
        return $query->with(['license', 'programmingLanguages', 'typeCategory']);
    }

    public function toSearchableArray(): array
    {
        return [
            'id'                    => (string) $this->id,
            'name'                  => $this->name ?? '',
            'description'           => $this->description ?? '',
            'tech_stack'            => $this->tech_stack ?? '',
            'associated_authors'    => $this->associated_authors ?? '',
            // Not $this->license — that resolves the `license` FK column
            // (an int), not the license() relation, since Eloquent prefers a
            // same-named attribute over a same-named relation method.
            'license'               => $this->getRelationValue('license')->label ?? '',
            'programmingLanguages'  => $this->programmingLanguages->pluck('name')->all(),
            'typeCategory'          => $this->typeCategory->pluck('name')->all(),
            'status'                => $this->status,
            'partnerContext'        => $this->partner_context ?? config('partners.default'),
        ];
    }

    public function typesenseSearchParameters(): array
    {
        return [
            'query_by'         => 'name,description,tech_stack,associated_authors',
            'query_by_weights' => '5,4,1,2',
        ];
    }

    public function typesenseCollectionSchema(): array
    {
        return [
            'name' => $this->searchableAs(),
            'fields' => [
                [ 'name' => 'id',                   'type' => 'string', ],
                [ 'name' => 'name',                 'type' => 'string', 'infix' => true, ],
                [ 'name' => 'description',          'type' => 'string', ],
                [ 'name' => 'tech_stack',           'type' => 'string', 'optional' => true, ],
                [ 'name' => 'associated_authors',   'type' => 'string', 'optional' => true, ],
                [ 'name' => 'license',               'type' => 'string',   'facet' => true, 'optional' => true, ],
                [ 'name' => 'programmingLanguages',  'type' => 'string[]', 'facet' => true, 'optional' => true, ],
                [ 'name' => 'typeCategory',          'type' => 'string[]', 'facet' => true, 'optional' => true, ],
                [ 'name' => 'status',                'type' => 'string', ],
                [ 'name' => 'partnerContext',        'type' => 'string', 'optional' => true, ],
            ],
        ];
    }
}
