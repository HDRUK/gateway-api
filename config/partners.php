<?php

use App\Models\Dataset;
use App\Http\Resources\Api\V2\DatasetResource;
use App\Http\Resources\Api\V2\DatasetIndexResource;
use App\Models\ProjectGrant;
use App\Http\Resources\Api\V1\ProjectGrantResource;
use App\Http\Resources\Api\V1\ProjectGrantIndexResource;
use App\Models\CancerTypeFilter;
use App\Http\Resources\Api\V1\CancerTypeFilterResource;
use App\Http\Resources\Api\V1\CancerTypeFilterIndexResource;
use App\Services\CrukAuthService;
use App\Http\Resources\Api\V1\AuthResource;
use App\Partners\Abpi\AbpiExtension;

/**
 * Partner context configuration.
 *
 * Controls which Resource class is used to shape API responses depending
 * on the active partner. The partner is resolved from (in priority order):
 *   1. x-partner-context request header
 *   2. DEFAULT_PARTNER_CONTEXT environment variable
 *   3. Fallback: HDRUK
 *
 * Adding a new partner
 * --------------------
 * 1. Create your resource subclass, e.g.:
 *      app/Http/Resources/PartnerXDatasetResource.php
 *
 * 2. Add the partner entry below:
 *      'PARTNER_X' => [
 *          Dataset::class => \App\Http\Resources\PartnerXDatasetResource::class,
 *      ],
 *
 * 3. In the partner's deployment, set:
 *      DEFAULT_PARTNER_CONTEXT=PARTNER_X
 *    or send the header:
 *      x-partner-context: PARTNER_X
 *
 * If a partner does not define an override for a specific model, the HDRUK
 * default for that model is used automatically.
 */
return [

    /*
    |--------------------------------------------------------------------------
    | Default partner
    |--------------------------------------------------------------------------
    */
    'default' => env('DEFAULT_PARTNER_CONTEXT', 'HDRUK'),

    /*
    |--------------------------------------------------------------------------
    | Cross-context read (HDRUK portal safeguard)
    |--------------------------------------------------------------------------
    | Which partner contexts the HDRUK operator context may read and render is
    | controlled by the RenderSchemaCRUK / RenderSchemaPRUK / RenderSchemaCROCOD /
    | RenderSchemaABPI feature flags, not by config. See PartnerContext::CROSS_CONTEXT_FLAGS.
    */

    /*
    |--------------------------------------------------------------------------
    | Partner extensions
    |--------------------------------------------------------------------------
    | What a partner adds to core dataset behaviour - search fields, result
    | card facts, dataset page extras - keyed by the record's partner context.
    | Core code finds them through App\Partners\PartnerExtensions and never
    | names a partner. See App\Partners\PartnerExtension.
    */
    'extensions' => [
        'ABPI' => AbpiExtension::class,
    ],

    /*
    |--------------------------------------------------------------------------
    | Detail (show) resource map
    |--------------------------------------------------------------------------
    | Keyed by partner identifier → model class → resource class.
    */
    'resources' => [

        'HDRUK' => [
            Dataset::class => DatasetResource::class,
            ProjectGrant::class => ProjectGrantResource::class,
            CancerTypeFilter::class => CancerTypeFilterResource::class,
            CrukAuthService::class => AuthResource::class,
        ],

        // 'PARTNER_X' => [
        //     Dataset::class => \App\Http\Resources\PartnerXDatasetResource::class,
        // ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Index (listing) resource map
    |--------------------------------------------------------------------------
    | Separate map for paginated list responses, which typically return a
    | lighter payload than the full detail resource.
    */
    'index_resources' => [

        'HDRUK' => [
            Dataset::class => DatasetIndexResource::class,
            ProjectGrant::class => ProjectGrantIndexResource::class,
            CancerTypeFilter::class => CancerTypeFilterIndexResource::class,
        ],

        // 'PARTNER_X' => [
        //     Dataset::class => \App\Http\Resources\PartnerXDatasetIndexResource::class,
        // ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Output schema defaults
    |--------------------------------------------------------------------------
    | The TRASER translation target for each partner. These are used as the
    | fallback when no x-schema-model / x-schema-version header is sent.
    | Per-request headers always take priority over these defaults.
    |
    | 'model'   — schema model name passed to TRASER (e.g. 'HDRUK', 'CRUK')
    | 'version' — schema version string; null lets TRASER use its own default
    |
    | Note: the internal storage format is always GWDM — that is managed
    | separately by GwdmVersionContext and is unrelated to this section.
    */
    'schema' => [

        'HDRUK' => ['model' => 'HDRUK', 'version' => env('HDRUK_CURRENT_VERSION', '4.0.0')],
        'CRUK'  => ['model' => 'CRUK',  'version' => '1.1.0'],
        'PRUK'  => ['model' => 'PRUK',  'version' => '1.0.0'],
        // Trial case studies, stored as GWDM 2.3 records with recordType caseStudy.
        'CROCOD' => ['model' => 'CROCOD', 'version' => '1.0.0'],
        'ABPI'  => ['model' => 'ABPI',  'version' => '1.0.0'],

    ],

    /*
    |--------------------------------------------------------------------------
    | Partner display names
    |--------------------------------------------------------------------------
    | The organisation behind each partner context, for display to users - the
    | "via Cancer Research UK" provenance line on a search result.
    |
    | Deliberately separate from 'schema' above: that is the translation target
    | for a caller, a property of the request, while this names the context that
    | owns a record. The two diverge - CROCOD datasets use the CROCOD schema but
    | come from the University of Dundee - and a context needs a name whether or
    | not it has a translation target.
    */
    'names' => [

        'HDRUK' => 'Health Data Research UK',
        'CRUK' => 'Cancer Research UK',
        'PRUK' => 'Population Research UK',
        'CROCOD' => 'University of Dundee',
        'ABPI' => 'Association of the British Pharmaceutical Industry',

    ],

];
