<?php

namespace App\Services\Search;

use App\Models\Dataset;
use App\Models\DataAccessTemplate;
use App\Models\Team;
use App\Services\DatasetService;
use App\Services\Gwdm\GwdmHandlerFactory;
use Illuminate\Support\Arr;
use Config;

class DatasetHydrator
{
    /** @var array<string, int> active dataset ids by pid, for ABPI links */
    private array $linkedIdsByPid = [];

    public function hydrate(array $hits, string $viewType = 'full'): array
    {
        $matchedIds = array_map(fn ($h) => (int)$h['_id'], $hits);

        // Single query for all datasets + team + latestMetadata (replaces N individual queries)
        $models = Dataset::with(['team', 'latestMetadata'])
            ->whereIn('id', $matchedIds)
            ->get()
            ->keyBy('id');

        // Batch-load DAR templates grouped by team_id (replaces 1 query per result)
        $teamIds = $models->pluck('team_id')->unique()->values()->all();

        $publishedDarByTeam = DataAccessTemplate::whereIn('team_id', $teamIds)
            ->where('published', 1)
            ->get()
            ->groupBy('team_id');

        // Batch-load DataProviderColl memberships (replaces 2 queries per result)
        $dataProviderCollsByTeam = DataProviderCollLoader::forTeamIds($teamIds);

        // Reconstruct each model's latest metadata once, keyed by dataset id, then
        // reuse it for both the PID-collection and hydration passes. Passing the
        // loaded row as `prefetched` keeps snapshots query-free (and delta rows,
        // whose metadata column is empty, get reconstructed from the snapshot).
        $metadataByDatasetId = [];
        $pidsToResolve = [];
        $linkedPids = [];
        foreach ($models as $model) {
            $latestVersion = $model->latestMetadata;
            if (!$latestVersion) {
                continue;
            }

            $envelope = app(DatasetService::class)->getReconstructedMetadataEnvelope(
                $model->id,
                $latestVersion->version,
                false,
                $latestVersion,
            );
            $metadata = $envelope['metadata'] ?? null;

            if (!$metadata) {
                continue;
            }

            $metadataByDatasetId[$model->id] = $metadata;

            $gatewayId = Arr::get($metadata, 'summary.publisher.gatewayId');
            if ($gatewayId && str_contains((string)$gatewayId, '-')) {
                $pidsToResolve[] = $gatewayId;
            }

            if (isset($metadata['abpi'])) {
                foreach (Arr::get($metadata, 'linkage.datasetLinkage.linkedDatasets') ?? [] as $link) {
                    if (!empty($link['pid'])) {
                        $linkedPids[] = $link['pid'];
                    }
                }
            }
        }

        $teamsByPid = !empty($pidsToResolve)
            ? Team::whereIn('pid', array_unique($pidsToResolve))->get()->keyBy('pid')
            : collect();

        // The active Gateway datasets ABPI entries link to, by pid.
        $this->linkedIdsByPid = !empty($linkedPids)
            ? Dataset::whereIn('pid', array_unique($linkedPids))
                ->where('status', Dataset::STATUS_ACTIVE)
                ->pluck('id', 'pid')
                ->all()
            : [];

        // Hydrate hits in O(1) per result using keyed collections
        foreach ($hits as $i => $hit) {
            $model = $models[(int)$hit['_id']] ?? null;
            if (!$model) {
                \Log::warning('No dataset found for search hit id=' . $hit['_id'] . ' — check search index / DB sync');
                unset($hits[$i]);
                continue;
            }

            $latestVersion = $model->latestMetadata;
            if (!$latestVersion) {
                \Log::warning('No version found for dataset id=' . $model->id);
                unset($hits[$i]);
                continue;
            }

            $metadata = $metadataByDatasetId[$model->id] ?? null;
            if (!$metadata) {
                \Log::warning('Missing metadata structure for dataset version id=' . $latestVersion->id . ', dataset id=' . $model->id);
                unset($hits[$i]);
                continue;
            }

            // Resolve gatewayId (PID to integer ID)
            $gatewayId = $metadata['summary']['publisher']['gatewayId'] ?? null;
            if ($gatewayId && str_contains((string)$gatewayId, '-')) {
                $team = $teamsByPid->get($gatewayId);
                if ($team) {
                    $metadata['summary']['publisher']['gatewayId'] = $team->id;
                }
            } else {
                $metadata['summary']['publisher']['gatewayId'] = (int)$gatewayId;
            }

            $hits[$i]['_source']['created_at'] = $model->created_at;
            $hits[$i]['_source']['updated_at'] = $model->updated_at;

            $hits[$i]['metadata'] = strtolower($viewType) === 'mini'
                ? $this->trimPayload($metadata, $latestVersion->gwdm_version)
                : $metadata;

            if (!$model->team) {
                \Log::warning('No team found for dataset id=' . $model->id . ', team_id=' . $model->team_id . ' — likely soft-deleted');
                unset($hits[$i]);
                continue;
            }

            $hits[$i]['isCohortDiscovery'] = $model->is_cohort_discovery;
            $hits[$i]['dataProviderColl'] = $dataProviderCollsByTeam->get($model->team_id, []);
            // Partner provenance for the result row. partner_context matches the
            // dataset endpoint's field; partner_name is the organisation to show
            // in the "via ..." line, and is present only when the owning context
            // is not this deployment's own - a record from our own context needs
            // no provenance line.
            $hits[$i]['partner_context'] = $model->partner_context;
            $hits[$i]['partner_name'] = $this->foreignPartnerName($model->partner_context);

            $hits[$i]['team'] = [
                'id'                        => $model->team->id,
                'is_question_bank'          => $model->team->is_question_bank,
                'has_published_dar_template' => $publishedDarByTeam->has($model->team_id),
                'name'                      => $model->team->name,
                'member_of'                 => $model->team->member_of,
                'is_dar'                    => $model->team->is_dar,
                'dar_modal_header'          => $model->team->dar_modal_header,
                'dar_modal_content'         => $model->team->dar_modal_content,
                'dar_modal_footer'          => $model->team->dar_modal_footer,
            ];
        }

        return array_values($hits);
    }

    /**
     * The display name of a partner context, or null when it is this
     * deployment's own context (or has no configured name).
     */
    private function foreignPartnerName(?string $partnerContext): ?string
    {
        $default = Config::get('partners.default', 'HDRUK');

        if ($partnerContext === null || $partnerContext === $default) {
            return null;
        }

        return Config::get('partners.names.' . $partnerContext);
    }

    private function trimPayload(array $metadata, ?string $gwdmVersion = null): array
    {
        $materialTypes = $this->getMaterialTypes($metadata, $gwdmVersion);
        $containsBioSamples = !empty($materialTypes);
        $hasTechnicalMetadata = (bool)count(Arr::get($metadata, 'structuralMetadata') ?? []);

        $accessServiceCategory = $metadata['accessibility']['access']['accessServiceCategory'] ?? null;

        // The facts an ABPI BioBanks result card shows. Always present (null
        // for non-ABPI records) so the payload shape doesn't vary by partner.
        // alsoOnGateway links by id, not the stored url, which carries the
        // host of the site that imported it.
        $abpi = isset($metadata['abpi']) ? [
            'size' => Arr::get($metadata, 'abpi.identification.size'),
            'sampleTypes' => Arr::get($metadata, 'abpi.diseaseAreaSamplesAndData.sampleTypes'),
            'alsoOnGateway' => $this->alsoOnGateway($metadata),
        ] : null;

        $minimumKeys = ['summary', 'provenance', 'accessibility'];
        foreach (array_keys($metadata) as $key) {
            if (!in_array($key, $minimumKeys)) {
                unset($metadata[$key]);
            }
        }

        $metadata['additional']['containsBioSamples'] = $containsBioSamples;
        $metadata['accessibility']['access']['accessServiceCategory'] = $accessServiceCategory;
        $metadata['additional']['hasTechnicalMetadata'] = $hasTechnicalMetadata;
        $metadata['additional']['abpi'] = $abpi;

        return $metadata;
    }

    /**
     * @return array<int, array{id: int, title: string|null}>
     */
    private function alsoOnGateway(array $metadata): array
    {
        $links = [];
        foreach (Arr::get($metadata, 'linkage.datasetLinkage.linkedDatasets') ?? [] as $link) {
            $id = $this->linkedIdsByPid[$link['pid'] ?? ''] ?? null;
            if ($id !== null) {
                $links[] = ['id' => (int) $id, 'title' => $link['title'] ?? null];
            }
        }

        return $links;
    }

    private function getMaterialTypes(array $metadata, ?string $gwdmVersion = null): ?array
    {
        // Resolve against the row's own GWDM version, not the app default.
        return app(GwdmHandlerFactory::class)
            ->resolve($gwdmVersion ?? Config::get('metadata.GWDM.version'))
            ->getMaterialTypes($metadata);
    }
}
