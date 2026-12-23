<?php

namespace App\Services\Search;

use App\Models\DatasetVersion;
use App\Services\TypesenseService;

class WaveIndex
{
    public const FIELD = 'waveOfPids';

    public const IS_WAVE = 'isWave';

    private const PAGE_SIZE = 250;

    public function __construct(private readonly TypesenseService $typesense)
    {
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public static function schemaFields(): array
    {
        return [
            ['name' => self::FIELD, 'type' => 'string[]', 'facet' => true, 'optional' => true],
            ['name' => self::IS_WAVE, 'type' => 'bool', 'facet' => true, 'optional' => true],
        ];
    }

    /**
     * @return int[]
     */
    public function datasetIdsNamingStudy(string $studyPid): array
    {
        $collection = (new DatasetVersion())->searchableAs();
        $params = [
            'filter_by' => self::FIELD . ':=[`' . str_replace('`', '', $studyPid) . '`]',
            'include_fields' => 'dataset_id',
            'per_page' => self::PAGE_SIZE,
        ];

        $ids = [];
        $page = 1;
        do {
            $result = $this->typesense->rawSearch($collection, '*', [...$params, 'page' => $page]);
            $hits = $result['hits'] ?? [];
            foreach ($hits as $hit) {
                $ids[] = (int) $hit['document']['dataset_id'];
            }
            $page++;
        } while ($hits !== [] && count($ids) < ($result['found'] ?? 0));

        return array_values(array_unique($ids));
    }
}
