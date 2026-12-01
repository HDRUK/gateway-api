<?php

namespace App\Http\Controllers\Api\V2;

use App\Context\PartnerContext;
use App\Http\Controllers\Controller;
use App\Http\Requests\Dataset\CompareDatasets;
use App\Models\Dataset;
use App\Services\Comparison\DatasetComparison;
use App\Services\Comparison\FieldComparator;
use App\Services\Comparison\VariableAffinityFactory;
use App\Services\Comparison\VariableMatcher;
use App\Services\DatasetService;
use App\Services\Search\VariableIndex;
use Illuminate\Http\JsonResponse;

class DatasetComparisonController extends Controller
{
    public function __construct(
        private readonly DatasetService $datasets,
        private readonly PartnerContext $partnerContext,
        private readonly VariableIndex $variableIndex,
        private readonly VariableAffinityFactory $affinities,
    ) {
    }

    /**
     * Datasets' metadata side by side, with a similarity call for every field
     * of each against the first (see config/comparison.php). Each dataset's latest version is
     * compared; variables are left out (they have their own comparison:
     * POST /search/variables).
     *
     * @OA\Post(
     *      path="/api/v2/datasets/compare",
     *      operationId="compare_datasets_v2",
     *      summary="Compare datasets",
     *      description="Returns each dataset's metadata and, for each field, how alike each dataset is to the first: identical, similar, different, or missing when either has no value.",
     *      tags={"Datasets"},
     *      @OA\RequestBody(
     *          required=true,
     *          @OA\JsonContent(
     *              required={"dataset_ids"},
     *              @OA\Property(property="dataset_ids", type="array", @OA\Items(type="integer"), example={11, 12})
     *          )
     *      ),
     *      @OA\Response(response=200, description="Success"),
     *      @OA\Response(response=400, description="Not between 2 and comparison.max_datasets distinct dataset ids"),
     *      @OA\Response(response=404, description="A dataset is unknown, not active, or not visible to this partner")
     * )
     */
    public function compare(CompareDatasets $request): JsonResponse
    {
        $ids = array_map('intval', (array) $request->input('dataset_ids'));

        $found = $this->activeDatasets($ids);
        if ($found instanceof JsonResponse) {
            return $found;
        }

        // In the order asked for, so the first id is always the first column.
        $datasets = array_map(fn (int $id) => $this->describe($found[$id]), $ids);

        $comparison = new DatasetComparison(new FieldComparator(config('comparison.thresholds')));

        return response()->json([
            'message' => 'success',
            // The first dataset asked for is the reference the others are compared with.
            'data' => ['datasets' => $datasets] + $comparison->compare(...array_column($datasets, 'metadata')),
        ]);
    }

    /**
     * The variables of 2 to comparison.max_datasets datasets linked into
     * groups by how alike their names and descriptions are (see
     * App\Services\Comparison\VariableMatcher::link()). No dataset is the
     * reference: every one is matched to every other, so the order asked for
     * is only the order the datasets come back in. Each dataset's latest
     * version is read.
     *
     * @OA\Post(
     *      path="/api/v2/datasets/compare/variables",
     *      operationId="compare_dataset_variables_v2",
     *      summary="Link the variables of 2 to 4 datasets",
     *      description="Groups variables that are alike one another, within each dataset and across them. Returns the groups (each variable says which dataset it is from and how close it is to the group's centre), and for each dataset its coverage and the variables in no group.",
     *      tags={"Datasets"},
     *      @OA\RequestBody(
     *          required=true,
     *          @OA\JsonContent(
     *              required={"dataset_ids"},
     *              @OA\Property(property="dataset_ids", type="array", minItems=2, maxItems=4, @OA\Items(type="integer"), example={11, 12, 13, 14})
     *          )
     *      ),
     *      @OA\Response(response=200, description="Success"),
     *      @OA\Response(response=400, description="Not between 2 and comparison.max_datasets distinct dataset ids"),
     *      @OA\Response(response=404, description="A dataset is unknown, not active, or not visible to this partner")
     * )
     */
    public function variables(CompareDatasets $request): JsonResponse
    {
        $ids = array_map('intval', (array) $request->input('dataset_ids'));

        $found = $this->activeDatasets($ids);
        if ($found instanceof JsonResponse) {
            return $found;
        }

        // In the order asked for: a dataset's position is its column.
        $versions = array_map(fn (int $id) => $found[$id]->latestVersion(), $ids);
        $documents = array_map($this->variableIndex->documentsFor(...), $versions);
        $sets = array_map($this->variablesOf(...), $documents);

        // When the search index is there, its embeddings veto links that rest
        // on words alone: "bmi" and "pgs_bmi" share a word, not a meaning.
        $affinity = $this->affinities->make(array_map(fn (array $docs) => array_column($docs, 'id'), $documents));

        $matchFrom = (float) config('comparison.variables.match_from');
        $matcher = new VariableMatcher(
            new FieldComparator(config('comparison.thresholds')),
            $matchFrom,
            $affinity,
            $this->affinities->minimum(),
        );

        return response()->json([
            'message' => 'success',
            'data' => [
                'datasets' => array_map(fn (int $id, $version, array $variables) => [
                    'id' => $id,
                    'title' => $version->title,
                    'publisherName' => $found[$id]->team?->name,
                    'variableCount' => count($variables),
                ], $ids, $versions, $sets),
                'matchFrom' => $matchFrom,
            ] + $matcher->link($sets),
        ]);
    }

    /**
     * The datasets asked for, by id, or the 404 to return: all must be active
     * and visible to the caller's partner, as for any dataset read.
     *
     * @param  int[]  $ids
     * @return \Illuminate\Support\Collection<int, Dataset>|JsonResponse
     */
    private function activeDatasets(array $ids)
    {
        $found = Dataset::with('team')
            ->where('status', Dataset::STATUS_ACTIVE)
            ->forPartnerContext($this->partnerContext->getPartner())
            ->whereIn('id', $ids)
            ->get()
            ->keyBy('id');

        $missing = array_values(array_diff($ids, $found->keys()->all()));

        return $missing === []
            ? $found
            : response()->json(['message' => 'Dataset not found: '.implode(', ', $missing)], 404);
    }

    /**
     * A dataset's variables as a client renders them: the search index's
     * documents carry more (ids, partner, indexing fields) than it needs.
     *
     * @param  array<int, array<string, mixed>>  $documents  VariableIndex::documentsFor()
     * @return array<int, array{table: string, name: string, description: string, dataType: string}>
     */
    private function variablesOf(array $documents): array
    {
        return array_map(fn (array $document) => [
            'table' => $document['tableName'],
            'name' => $document['name'],
            'description' => $document['description'],
            'dataType' => $document['dataType'],
        ], $documents);
    }

    /** One dataset's latest version, ready to render beside another. */
    private function describe(Dataset $dataset): array
    {
        $version = $dataset->latestVersion();
        $envelope = $this->datasets->getReconstructedMetadataEnvelope(
            $dataset->id,
            $version->version,
            false,
            $version,
        );

        $metadata = (array) ($envelope['metadata'] ?? []);
        // The variables are the other tab, and by far the largest part.
        unset($metadata['structuralMetadata']);

        return [
            'id' => $dataset->id,
            'title' => $version->title,
            'publisherName' => $dataset->team?->name,
            'gwdmVersion' => $version->gwdm_version,
            'metadata' => $metadata,
        ];
    }
}
