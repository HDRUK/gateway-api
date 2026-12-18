<?php

return [

    'search_rate_limit' => (int) env('TYPESENSE_SEARCH_RATE_LIMIT', 30),
    // Facet fields per type, comma-delimited for Typesense's facet_by param.
    // Must match `facet => true` in the corresponding model's typesenseCollectionSchema().
    // Partner extensions' facet fields are added to datasets' at search time
    // (App\Partners\PartnerExtensions::facetFields), so none is listed here.
    'facet_map' => [
        'datasets'                => 'publisherName,keywords,dataType,dataSubType,geographicLocation,formatAndStandards,accessService,containsBioSamples,sampleAvailability,isCohortDiscovery,dataProviderColl,collectionNames,dataUseTitles,deliveryLeadTime,waveType,recruitmentStatus,followUpFrequency,isLongitudinal,isFamilyBased',
        'tools'                   => 'license,programmingLanguages,typeCategory',
        'collections'             => 'publisherName,datasetTitles,dataProviderColl',
        'dur'                     => 'publisherName,sector,datasetTitles,collectionNames,dataProviderColl,accessType',
        'publications'            => 'publicationType,datasetTitles,datasetLinkTypes',
        'data_custodian_networks' => 'publisherNames,datasetTitles',
        'data_custodians'         => 'datasetTitles,dataType,geographicLocation',
    ],

    // Fields callers may pass as pipe-delimited V2 filters (?publisherName=PIONEER|SAIL).
    // Only known facet fields are forwarded — keeps pagination/sort params out of filter_by.
    'filterable_map' => [
        'datasets'                => ['publisherName', 'keywords', 'dataType', 'dataSubType', 'geographicLocation', 'formatAndStandards', 'accessService', 'containsBioSamples', 'sampleAvailability', 'isCohortDiscovery', 'dataProviderColl', 'collectionNames', 'dataUseTitles', 'startDate', 'endDate', 'deliveryLeadTime', 'waveType', 'recruitmentStatus', 'followUpFrequency', 'isLongitudinal', 'isFamilyBased', 'partnerContext'],
        'tools'                   => ['license', 'programmingLanguages', 'typeCategory'],
        'collections'             => ['publisherName', 'datasetTitles', 'dataProviderColl'],
        'dur'                     => ['publisherName', 'sector', 'datasetTitles', 'collectionNames', 'dataProviderColl', 'accessType'],
        'publications'            => ['publicationType', 'datasetTitles', 'datasetLinkTypes'],
        'data_custodian_networks' => ['publisherNames', 'datasetTitles'],
        'data_custodians'         => ['datasetTitles', 'dataType', 'geographicLocation'],
    ],

    // Fields the V2 `advanced` rule tree may use, by kind (see
    // App\Services\Search\AdvancedQueryCompiler). "list" fields match exact
    // values, "number" fields a from/to range, and "overlap" fields are a
    // virtual range checked against a record's own min/max fields.
    'advanced_map' => [
        'datasets' => [
            'keywords'           => ['kind' => 'list'],
            'publisherName'      => ['kind' => 'list'],
            'dataType'           => ['kind' => 'list'],
            'dataSubType'        => ['kind' => 'list'],
            'geographicLocation' => ['kind' => 'list'],
            'formatAndStandards' => ['kind' => 'list'],
            'accessService'      => ['kind' => 'list'],
            'sampleAvailability' => ['kind' => 'list'],
            'collectionNames'    => ['kind' => 'list'],
            'deliveryLeadTime'   => ['kind' => 'list'],
            'waveType'           => ['kind' => 'list'],
            'recruitmentStatus'  => ['kind' => 'list'],
            'followUpFrequency'  => ['kind' => 'list'],
            'containsBioSamples' => ['kind' => 'boolean'],
            'isCohortDiscovery'  => ['kind' => 'boolean'],
            'isLongitudinal'     => ['kind' => 'boolean'],
            'isFamilyBased'      => ['kind' => 'boolean'],
            'populationSize'     => ['kind' => 'number'],
            'startYear'          => ['kind' => 'number'],
            'endYear'            => ['kind' => 'number'],
            'ageRange'           => ['kind' => 'overlap', 'min' => 'ageRangeMin', 'max' => 'ageRangeMax'],
        ],
    ],

    // typesense:reindex / ReindexTypesenseEntity (App\Services\Search\CollectionReindexer).
    // The lock stops two reindexes of one entity overlapping. It's renewed
    // after every chunk, so it only has to outlast one chunk (scout.chunk.searchable
    // records); a run that dies frees it within lock_seconds.
    'reindex' => [
        'lock_seconds' => (int) env('TYPESENSE_REINDEX_LOCK_SECONDS', 300),
    ],

    // Variable search: one document per structural metadata column, matched
    // by meaning through Typesense's built-in embedding model (downloaded by
    // Typesense itself on first collection create - no external API).
    'variables' => [
        'enabled'            => env('TYPESENSE_VARIABLES_ENABLED', true),
        'collection'         => 'dataset_variables',
        // Partners whose datasets have their variables indexed, comma-separated;
        // empty indexes every partner. Variable search only returns the
        // caller's own partner's variables, so only partners using it need
        // them - embedding is slow, and HDRUK alone is days of it.
        'partners'           => 'PRUK',
        'model'              => env('TYPESENSE_VARIABLES_MODEL', 'ts/all-MiniLM-L12-v2'),
        // Cosine distance; lower is closer. 0.70 keeps "GHQ-12 total score"
        // for "mental health" but drops "employment status".
        'distance_threshold' => (float) env('TYPESENSE_VARIABLES_DISTANCE', 0.70),
        // Typo tolerance for the keyword half of the hybrid search.
        'num_typos'          => (int) env('TYPESENSE_VARIABLES_NUM_TYPOS', 1),
        // Nearest neighbours the vector half considers before the distance cut-off.
        'vector_candidates'  => (int) env('TYPESENSE_VARIABLES_VECTOR_CANDIDATES', 2000),
        // Datasets one term can reach (Typesense caps per_page at 250).
        'hits_per_term'      => (int) env('TYPESENSE_VARIABLES_HITS_PER_TERM', 250),
        'max_terms'          => 6,
        'max_datasets'       => 50,
        'per_dataset'        => 25,
        // Typesense embeds as it imports, so a large dataset in one request
        // can outlast a proxy's timeout. Variables go in batches instead,
        // each allowed this many seconds.
        'import_batch_size'  => (int) env('TYPESENSE_VARIABLES_IMPORT_BATCH_SIZE', 100),
        'import_timeout'     => (int) env('TYPESENSE_VARIABLES_IMPORT_TIMEOUT', 120),
    ],


    // metadata.summary search: one document per summary field, matched
    // by meaning through Typesense's built-in embedding model.
    'summary_embedding_config' => [
        'enabled'            => env('TYPESENSE_SUMMARY_EMBEDDING_ENABLED', false),
        'collection'         => 'metadata_summary',
        'model'              => env('TYPESENSE_SUMMARY_EMBEDDING_MODEL', 'ts/gte-small'),
        'distance_threshold' => (float) env('TYPESENSE_SUMMARY_EMBEDDING_DISTANCE', 0.19),
        'num_typos'          => (int) env('TYPESENSE_SUMMARY_EMBEDDING_NUM_TYPOS', 2),
        'vector_candidates'  => (int) env('TYPESENSE_SUMMARY_EMBEDDING_VECTOR_CANDIDATES', 2000),
        // Datasets one term can reach (Typesense caps per_page at 250).
        'hits_per_term'      => (int) env('TYPESENSE_SUMMARY_EMBEDDING_HITS_PER_TERM', 250),
        'partners'           => '', //empty indexes every partner
        'max_terms'          => 6,
        'max_datasets'       => 50,
        'per_dataset'        => 5,

        // Display tiers for each result's similarity.
        // "exact" when a word match has no distance.
        'similarity_tiers'   => [
            'strong' => (float) env('TYPESENSE_SUMMARY_EMBEDDING_TIER_STRONG', 0.13),
            'good'   => (float) env('TYPESENSE_SUMMARY_EMBEDDING_TIER_GOOD', 0.16),
        ],

        // Typesense embeds as it imports, so a large dataset in one request
        // can outlast a proxy's timeout. Documents go in batches instead,
        // each allowed this many seconds.
        'import_batch_size'  => (int) env('TYPESENSE_SUMMARY_EMBEDDING_IMPORT_BATCH_SIZE', 100),
        'import_timeout'     => (int) env('TYPESENSE_SUMMARY_EMBEDDING_IMPORT_TIMEOUT', 120),
    ],

];
