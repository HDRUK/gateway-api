<?php

namespace App\Services\Waves;

use App\Models\Dataset;
use App\Services\DatasetService;
use App\Services\Gwdm\GwdmHandlerFactory;
use App\Services\Search\WaveIndex;

class DatasetWaves
{
    public function __construct(
        private readonly WaveIndex $waveIndex,
        private readonly DatasetService $datasetService,
        private readonly GwdmHandlerFactory $handlers,
    ) {
    }

    /**
     * @return Wave[]
     */
    public function forStudy(Dataset $study, ?string $partnerContext): array
    {
        $candidateIds = $this->waveIndex->datasetIdsNamingStudy($study->pid);

        if ($candidateIds === []) {
            return [];
        }

        return Dataset::with('latestMetadata')
            ->where('status', Dataset::STATUS_ACTIVE)
            ->forPartnerContext($partnerContext)
            ->whereIn('id', $candidateIds)
            ->whereKeyNot($study->id)
            ->get()
            ->map(fn (Dataset $dataset) => $this->toWave($dataset, $study->pid))
            ->filter()
            ->sort(fn (Wave $a, Wave $b) => $this->sortKey($a) <=> $this->sortKey($b))
            ->values()
            ->all();
    }

    private function toWave(Dataset $dataset, string $studyPid): ?Wave
    {
        $version = $dataset->latestMetadata;
        if (! $version) {
            return null;
        }

        $envelope = $this->datasetService->getReconstructedMetadataEnvelope(
            $dataset->id,
            $version->version,
            false,
            $version,
            applySupplementary: false,
        );

        $studyPids = $this->handlers
            ->resolve($envelope['gwdmVersion'] ?? $version->gwdm_version ?? '2.0')
            ->waveOfStudyPids($envelope);

        if (! in_array($studyPid, $studyPids, true)) {
            return null;
        }

        $metadata = $envelope['metadata'] ?? [];
        $number = data_get($metadata, 'population.wave.waveNumber');

        return new Wave(
            id: $dataset->id,
            pid: $dataset->pid,
            title: (string) data_get($metadata, 'summary.title', ''),
            waveId: $this->stringOrNull(data_get($metadata, 'population.wave.waveId')),
            type: $this->stringOrNull(data_get($metadata, 'population.wave.waveType')),
            number: is_numeric($number) ? (int) $number : null,
            label: $this->stringOrNull(data_get($metadata, 'population.wave.label')),
            startDate: $this->stringOrNull(data_get($metadata, 'provenance.temporal.startDate')),
            endDate: $this->stringOrNull(data_get($metadata, 'provenance.temporal.endDate')),
        );
    }

    /**
     * @return array{0: bool, 1: int, 2: bool, 3: string, 4: string}
     */
    private function sortKey(Wave $wave): array
    {
        return [
            $wave->number === null,
            $wave->number ?? 0,
            $wave->startDate === null,
            $wave->startDate ?? '',
            $wave->pid,
        ];
    }

    private function stringOrNull(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
