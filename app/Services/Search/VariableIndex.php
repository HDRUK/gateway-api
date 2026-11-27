<?php

namespace App\Services\Search;

use App\Models\Dataset;
use App\Models\DatasetVersion;
use App\Services\DatasetService;
use App\Services\TypesenseService;
use Illuminate\Support\Facades\Log;
use App\Services\Search\SearchTraits\IndexesEmbeddedDocuments;

/**
 * The Typesense collection behind variable search: one document per column
 * of a dataset's structural metadata, embedded from its readable name and
 * description so a search for "depression measures" finds "PHQ-9 total".
 *
 * Only the dataset's indexed version (DatasetVersion::shouldBeSearchable)
 * contributes, so the variables always match what dataset search shows.
 */
class VariableIndex
{
    use IndexesEmbeddedDocuments;    
    private ?TypesenseService $writer = null;

    public function __construct(private readonly TypesenseService $typesense)
    {
    }
    public static function configKey(): string
    {
        return 'typesense.variables';
    }

    protected static function defaultCollectionName(): string
    {
        return 'dataset_variables';
    }

    public static function documentNoun(): string
    {
        return 'variables';
    }

    // Variable search predates the switch, so it stays on unless config says otherwise.
    protected static function enabledByDefault(): bool
    {
        return true;
    }

    /**
     * Variable indexing follows Scout's driver, so tests and environments
     * without Typesense skip it rather than fail.
     */
    public static function enabled(): bool
    {
        return config('scout.driver') === 'typesense'
            && (bool) config('typesense.variables.enabled', true);
    }

    public static function collectionName(): string
    {
        return config('scout.prefix', '').config('typesense.variables.collection', 'dataset_variables');
    }

    /**
     * The partners whose variables are indexed (typesense.variables.partners);
     * empty means every partner.
     *
     * @return string[]
     */
    public static function partners(): array
    {
        return array_values(array_filter(array_map(
            fn (string $partner) => strtoupper(trim($partner)),
            explode(',', (string) config('typesense.variables.partners', ''))
        )));
    }

    public static function indexesPartner(string $partner): bool
    {
        $partners = self::partners();

        return $partners === [] || in_array(strtoupper($partner), $partners, true);
    }

    public function schema(): array
    {
        return [
            'name' => self::collectionName(),
            'fields' => [
                ['name' => 'dataset_id',     'type' => 'string', 'facet' => true],
                ['name' => 'datasetTitle',   'type' => 'string', 'optional' => true],
                ['name' => 'publisherName',  'type' => 'string', 'optional' => true],
                ['name' => 'partnerContext', 'type' => 'string', 'optional' => true],
                ['name' => 'tableName',      'type' => 'string', 'optional' => true],
                ['name' => 'tableIndex',     'type' => 'int32'],
                ['name' => 'columnIndex',    'type' => 'int32'],
                ['name' => 'name',           'type' => 'string'],
                // The column name with separators as spaces ("ghq12 score"),
                // so both keyword matching and the embedding read it as words.
                ['name' => 'label',          'type' => 'string'],
                ['name' => 'description',    'type' => 'string', 'optional' => true],
                ['name' => 'dataType',       'type' => 'string', 'optional' => true],
                [
                    'name' => 'embedding',
                    'type' => 'float[]',
                    'embed' => [
                        'from' => ['label', 'description'],
                        'model_config' => ['model_name' => config('typesense.variables.model')],
                    ],
                ],
            ],
            'default_sorting_field' => 'columnIndex',
        ];
    }


    /**
     * The variable documents for a dataset version, read from the
     * reconstructed GWDM envelope (delta versions carry no metadata).
     */
    public function documentsFor(DatasetVersion $version): array
    {
        $envelope = app(DatasetService::class)->getReconstructedMetadataEnvelope(
            $version->dataset_id,
            $version->version,
            false,
            $version,
        );

        $tables = data_get($envelope, 'metadata.structuralMetadata', []);
        if (is_string($tables)) {
            $tables = json_decode($tables, true) ?? [];
        }
        if (! is_array($tables) || ! array_is_list($tables)) {
            return [];
        }

        $base = [
            'dataset_id' => (string) $version->dataset_id,
            'datasetTitle' => (string) ($version->title ?? data_get($envelope, 'metadata.summary.title', '')),
            'publisherName' => (string) ($version->dataset?->team?->name ?? ''),
            'partnerContext' => (string) ($version->dataset?->partner_context ?? 'HDRUK'),
        ];

        $documents = [];
        foreach ($tables as $tableIndex => $table) {
            foreach (array_values((array) ($table['columns'] ?? [])) as $columnIndex => $column) {
                $name = trim((string) ($column['name'] ?? ''));
                if ($name === '') {
                    continue;
                }

                $documents[] = $base + [
                    'id' => "{$version->dataset_id}-{$tableIndex}-{$columnIndex}",
                    'tableName' => (string) ($table['name'] ?? ''),
                    'tableIndex' => $tableIndex,
                    'columnIndex' => $columnIndex,
                    'name' => $name,
                    'label' => self::labelFor($name),
                    'description' => trim((string) ($column['description'] ?? '')),
                    'dataType' => (string) ($column['dataType'] ?? ''),
                ];
            }
        }

        return $documents;
    }

    public static function labelFor(string $name): string
    {
        return trim(preg_replace('/[\s_.\-]+/', ' ', $name));
    }

}
