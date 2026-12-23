<?php

namespace App\Http\Controllers\Api\V2;

use App\Context\PartnerContext;
use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V2\WaveResource;
use App\Services\DatasetService;
use App\Services\Waves\DatasetWaves;
use Auditor;
use Illuminate\Http\JsonResponse;

class DatasetWavesController extends Controller
{
    public function __construct(
        private readonly DatasetService $datasetService,
        private readonly DatasetWaves $datasetWaves,
        private readonly PartnerContext $partnerContext,
    ) {
    }

    /**
     * @OA\Get(
     *    path="/api/v2/datasets/{id}/waves",
     *    operationId="fetch_dataset_waves_v2",
     *    tags={"Datasets"},
     *    summary="DatasetWavesController@index",
     *    description="The waves and sub-studies that name this dataset as their study, numbered waves first",
     *    @OA\Parameter(
     *       name="id",
     *       in="path",
     *       description="dataset id",
     *       required=true,
     *       example="1",
     *       @OA\Schema(type="integer")
     *    ),
     *    @OA\Response(
     *       response="200",
     *       description="Success response",
     *       @OA\JsonContent(
     *          @OA\Property(property="message", type="string", example="success"),
     *          @OA\Property(property="data", type="array",
     *             @OA\Items(
     *                @OA\Property(property="id", type="integer", example=12),
     *                @OA\Property(property="pid", type="string"),
     *                @OA\Property(property="title", type="string"),
     *                @OA\Property(property="wave", type="object",
     *                   @OA\Property(property="id", type="string", nullable=true, example="wave-1"),
     *                   @OA\Property(property="type", type="string", nullable=true, example="Contact wave"),
     *                   @OA\Property(property="number", type="integer", nullable=true, example=1),
     *                   @OA\Property(property="label", type="string", nullable=true)
     *                ),
     *                @OA\Property(property="start_date", type="string", nullable=true, example="2000-03-01"),
     *                @OA\Property(property="end_date", type="string", nullable=true, example="2003-06-30")
     *             )
     *          )
     *       )
     *    ),
     *    @OA\Response(response=404, description="Not found response",
     *       @OA\JsonContent(@OA\Property(property="message", type="string", example="Dataset not found"))
     *    )
     * )
     */
    public function index(int $id): JsonResponse
    {
        $partner = $this->partnerContext->getPartner();
        $study = $this->datasetService->findActive($id, $partner);

        if (! $study) {
            return response()->json(['message' => 'Dataset not found'], 404);
        }

        $waves = $this->datasetWaves->forStudy($study, $partner);

        Auditor::log([
            'action_type' => 'GET',
            'action_name' => class_basename($this) . '@' . __FUNCTION__,
            'description' => 'Dataset waves get ' . $id,
        ]);

        return WaveResource::collection($waves)
            ->additional(['message' => 'success'])
            ->response()
            ->setStatusCode(200);
    }
}
