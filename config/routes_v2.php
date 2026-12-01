<?php

return [
    // v2 collections
    [
        'name' => 'collections',
        'method' => 'get',
        'path' => '/collections',
        'methodController' => 'CollectionController@index',
        'namespaceController' => 'App\Http\Controllers\Api\V2',
        'middleware' => [
        ],
        'constraint' => [],
    ],
    [
        'name' => 'collections',
        'method' => 'get',
        'path' => '/collections/count/{field}',
        'methodController' => 'CollectionController@count',
        'namespaceController' => 'App\Http\Controllers\Api\V2',
        'middleware' => [
        ],
        'constraint' => [
            'field' => '[A-Za-z]+',
        ],
    ],
    [
        'name' => 'collections',
        'method' => 'get',
        'path' => '/collections/{id}',
        'methodController' => 'CollectionController@show',
        'namespaceController' => 'App\Http\Controllers\Api\V2',
        'middleware' => [
        ],
        'constraint' => [
            'id' => '[0-9]+',
        ],
    ],
    [
        'name' => 'collections',
        'method' => 'post',
        'path' => '/collections',
        'methodController' => 'CollectionController@store',
        'namespaceController' => 'App\Http\Controllers\Api\V2',
        'middleware' => [
            'jwt.verify',
        ],
        'constraint' => [],
    ],
    [
        'name' => 'collections',
        'method' => 'put',
        'path' => '/collections/{id}',
        'methodController' => 'CollectionController@update',
        'namespaceController' => 'App\Http\Controllers\Api\V2',
        'middleware' => [
            'jwt.verify',
        ],
        'constraint' => [
            'id' => '[0-9]+',
        ],
    ],
    [
        'name' => 'collections',
        'method' => 'patch',
        'path' => '/collections/{id}',
        'methodController' => 'CollectionController@edit',
        'namespaceController' => 'App\Http\Controllers\Api\V2',
        'middleware' => [
            'jwt.verify',
        ],
        'constraint' => [
            'id' => '[0-9]+',
        ],
    ],
    [
        'name' => 'collections',
        'method' => 'delete',
        'path' => '/collections/{id}',
        'methodController' => 'CollectionController@destroy',
        'namespaceController' => 'App\Http\Controllers\Api\V2',
        'middleware' => [
            'jwt.verify',
        ],
        'constraint' => [
            'id' => '[0-9]+',
        ],
    ],

    // v2 users/collections
    [
        'name' => 'collections',
        'method' => 'get',
        'path' => '/users/{userId}/collections/status/active',
        'methodController' => 'UserCollectionController@indexActive',
        'namespaceController' => 'App\Http\Controllers\Api\V2',
        'middleware' => [
            'jwt.verify',
        ],
        'constraint' => [
            'userId' => '[0-9]+',
        ],
    ],
    [
        'name' => 'collections',
        'method' => 'get',
        'path' => '/users/{userId}/collections/status/draft',
        'methodController' => 'UserCollectionController@indexDraft',
        'namespaceController' => 'App\Http\Controllers\Api\V2',
        'middleware' => [
            'jwt.verify',
        ],
        'constraint' => [
            'userId' => '[0-9]+',
        ],
    ],
    [
        'name' => 'collections',
        'method' => 'get',
        'path' => '/users/{userId}/collections/status/archived',
        'methodController' => 'UserCollectionController@indexArchived',
        'namespaceController' => 'App\Http\Controllers\Api\V2',
        'middleware' => [
            'jwt.verify',
        ],
        'constraint' => [
            'userId' => '[0-9]+',
        ],
    ],
    [
        'name' => 'user.collections.count',
        'method' => 'get',
        'path' => '/users/{userId}/collections/count/{field}',
        'methodController' => 'UserCollectionController@count',
        'namespaceController' => 'App\Http\Controllers\Api\V2',
        'middleware' => [
            'jwt.verify',
        ],
        'constraint' => [
            'userId' => '[0-9]+',
            'field' => 'status'
        ],
    ],
    [
        'name' => 'collections',
        'method' => 'get',
        'path' => '/users/{userId}/collections/{id}',
        'methodController' => 'UserCollectionController@show',
        'namespaceController' => 'App\Http\Controllers\Api\V2',
        'middleware' => [
            'jwt.verify',
        ],
        'constraint' => [
            'userId' => '[0-9]+',
            'id' => '[0-9]+',
        ],
    ],
    [
        'name' => 'collections',
        'method' => 'post',
        'path' => '/users/{userId}/collections',
        'methodController' => 'UserCollectionController@store',
        'namespaceController' => 'App\Http\Controllers\Api\V2',
        'middleware' => [
            'jwt.verify',
        ],
        'constraint' => [
            'userId' => '[0-9]+',
        ],
    ],
    [
        'name' => 'collections',
        'method' => 'put',
        'path' => 'users/{userId}/collections/{id}',
        'methodController' => 'UserCollectionController@update',
        'namespaceController' => 'App\Http\Controllers\Api\V2',
        'middleware' => [
            'jwt.verify',
        ],
        'constraint' => [
            'id' => '[0-9]+',
            'userId' => '[0-9]+',
        ],
    ],
    [
        'name' => 'collections',
        'method' => 'patch',
        'path' => 'users/{userId}/collections/{id}',
        'methodController' => 'UserCollectionController@edit',
        'namespaceController' => 'App\Http\Controllers\Api\V2',
        'middleware' => [
            'jwt.verify',
        ],
        'constraint' => [
            'id' => '[0-9]+',
            'userId' => '[0-9]+',
        ],
    ],
    [
        'name' => 'collections',
        'method' => 'delete',
        'path' => 'users/{userId}/collections/{id}',
        'methodController' => 'UserCollectionController@destroy',
        'namespaceController' => 'App\Http\Controllers\Api\V2',
        'middleware' => [
            'jwt.verify',
        ],
        'constraint' => [
            'id' => '[0-9]+',
            'userId' => '[0-9]+',
        ],
    ],

    // v2 teams/collections
    [
        'name' => 'collections',
        'method' => 'get',
        'path' => '/teams/{teamId}/collections/status/active',
        'methodController' => 'TeamCollectionController@indexActive',
        'namespaceController' => 'App\Http\Controllers\Api\V2',
        'middleware' => [
            'jwt.verify',
        ],
        'constraint' => [
            'teamId' => '[0-9]+',
        ],
    ],
    [
        'name' => 'collections',
        'method' => 'get',
        'path' => '/teams/{teamId}/collections/status/draft',
        'methodController' => 'TeamCollectionController@indexDraft',
        'namespaceController' => 'App\Http\Controllers\Api\V2',
        'middleware' => [
            'jwt.verify',
        ],
        'constraint' => [
            'teamId' => '[0-9]+',
        ],
    ],
    [
        'name' => 'collections',
        'method' => 'get',
        'path' => '/teams/{teamId}/collections/status/archived',
        'methodController' => 'TeamCollectionController@indexArchived',
        'namespaceController' => 'App\Http\Controllers\Api\V2',
        'middleware' => [
            'jwt.verify',
        ],
        'constraint' => [
            'teamId' => '[0-9]+',
        ],
    ],
    [
        'name' => 'team.collections.count',
        'method' => 'get',
        'path' => '/teams/{teamId}/collections/count/{field}',
        'methodController' => 'TeamCollectionController@count',
        'namespaceController' => 'App\Http\Controllers\Api\V2',
        'middleware' => ['jwt.verify'],
        'constraint' => [
            'teamId' => '[0-9]+',
            'field' => 'status'
        ],
    ],
    [
        'name' => 'collections',
        'method' => 'get',
        'path' => '/teams/{teamId}/collections/{id}',
        'methodController' => 'TeamCollectionController@show',
        'namespaceController' => 'App\Http\Controllers\Api\V2',
        'middleware' => [
            'jwt.verify',
        ],
        'constraint' => [
            'teamId' => '[0-9]+',
            'id' => '[0-9]+',
        ],
    ],
    [
        'name' => 'collections',
        'method' => 'post',
        'path' => '/teams/{teamId}/collections',
        'methodController' => 'TeamCollectionController@store',
        'namespaceController' => 'App\Http\Controllers\Api\V2',
        'middleware' => [
            'jwt.verify',
        ],
        'constraint' => [
            'teamId' => '[0-9]+',
        ],
    ],
    [
        'name' => 'collections',
        'method' => 'put',
        'path' => 'teams/{teamId}/collections/{id}',
        'methodController' => 'TeamCollectionController@update',
        'namespaceController' => 'App\Http\Controllers\Api\V2',
        'middleware' => [
            'jwt.verify',
        ],
        'constraint' => [
            'id' => '[0-9]+',
            'teamId' => '[0-9]+',
        ],
    ],
    [
        'name' => 'collections',
        'method' => 'patch',
        'path' => 'teams/{teamId}/collections/{id}',
        'methodController' => 'TeamCollectionController@edit',
        'namespaceController' => 'App\Http\Controllers\Api\V2',
        'middleware' => [
            'jwt.verify',
        ],
        'constraint' => [
            'id' => '[0-9]+',
            'teamId' => '[0-9]+',
        ],
    ],
    [
        'name' => 'collections',
        'method' => 'delete',
        'path' => 'teams/{teamId}/collections/{id}',
        'methodController' => 'TeamCollectionController@destroy',
        'namespaceController' => 'App\Http\Controllers\Api\V2',
        'middleware' => [
            'jwt.verify',
        ],
        'constraint' => [
            'id' => '[0-9]+',
            'teamId' => '[0-9]+',
        ],
    ],

    // v2 datasets
    [
        'name' => 'datasets_compare.post',
        'method' => 'post',
        'path' => '/datasets/compare',
        'methodController' => 'DatasetComparisonController@compare',
        'namespaceController' => 'App\\Http\\Controllers\\Api\\V2',
        'middleware' => [],
        'constraint' => [],
    ],
    [
        'name' => 'datasets_compare_variables.post',
        'method' => 'post',
        'path' => '/datasets/compare/variables',
        'methodController' => 'DatasetComparisonController@variables',
        'namespaceController' => 'App\\Http\\Controllers\\Api\\V2',
        'middleware' => [],
        'constraint' => [],
    ],
    [
        'name' => 'datasets',
        'method' => 'get',
        'path' => '/datasets',
        'methodController' => 'DatasetController@index',
        'namespaceController' => 'App\Http\Controllers\Api\V2',
        'middleware' => [],
        'constraint' => [],
    ],
    [
        'name' => 'datasets',
        'method' => 'get',
        'path' => '/datasets/{id}',
        'methodController' => 'DatasetController@showActive',
        'namespaceController' => 'App\Http\Controllers\Api\V2',
        'middleware' => [],
        'constraint' => [
            'id' => '[0-9]+',
        ],
    ],
    [
        'name' => 'datasets',
        'method' => 'post',
        'path' => '/datasets',
        'methodController' => 'DatasetController@store',
        'namespaceController' => 'App\Http\Controllers\Api\V2',
        'middleware' => [
            'jwt.verify',
            'check.access:permissions,datasets.create',
        ],
        'constraint' => [],
    ],
    [
        'name' => 'datasets',
        'method' => 'put',
        'path' => '/datasets/{id}',
        'methodController' => 'DatasetController@update',
        'namespaceController' => 'App\Http\Controllers\Api\V2',
        'middleware' => [
            'jwt.verify',
            'check.access:permissions,datasets.update',
        ],
        'constraint' => [
            'id', '[0-9]+'
        ],
    ],
    [
        'name' => 'datasets',
        'method' => 'patch',
        'path' => '/datasets/{id}',
        'methodController' => 'DatasetController@edit',
        'namespaceController' => 'App\Http\Controllers\Api\V2',
        'middleware' => [
            'jwt.verify',
            'check.access:permissions,datasets.update',
        ],
        'constraint' => [
            'id', '[0-9]+'
        ],
    ],
    [
        'name' => 'datasets',
        'method' => 'delete',
        'path' => '/datasets/{id}',
        'methodController' => 'DatasetController@destroy',
        'namespaceController' => 'App\Http\Controllers\Api\V2',
        'middleware' => [
            'jwt.verify',
            'check.access:permissions,datasets.delete',
        ],
        'constraint' => [
            'id', '[0-9]+'
        ],
    ],
    [
        'name' => 'datasets',
        'method' => 'put',
        'path' => '/datasets/{id}/cohort-discovery',
        'methodController' => 'DatasetController@updateIsCohortDiscovery',
        'namespaceController' => 'App\Http\Controllers\Api\V2',
        'middleware' => [
            'jwt.verify',
            'check.access:roles,hdruk.superadmin',
        ],
        'constraint' => [
            'id', '[0-9]+'
        ],
    ],

    // v2 teams/datasets
    [
        'name' => 'datasets',
        'method' => 'get',
        'path' => '/teams/{teamId}/datasets/status/{status}',
        'methodController' => 'TeamDatasetController@indexStatus',
        'namespaceController' => 'App\Http\Controllers\Api\V2',
        'middleware' => [
            'jwt.verify',
        ],
        'constraint' => [
            'teamId' => '[0-9]+',
            'status' => 'active|draft|archived'
        ],
    ],
    [
        'name' => 'datasets',
        'method' => 'get',
        'path' => '/teams/{teamId}/datasets/{id}',
        'methodController' => 'TeamDatasetController@show',
        'namespaceController' => 'App\Http\Controllers\Api\V2',
        'middleware' => [
            'jwt.verify',
        ],
        'constraint' => [
            'id' => '[0-9]+',
            'teamId' => '[0-9]+',
        ],
    ],
    [
        'name' => 'datasets',
        'method' => 'get',
        'path' => '/teams/{teamId}/datasets/count/{field}',
        'methodController' => 'TeamDatasetController@count',
        'namespaceController' => 'App\Http\Controllers\Api\V2',
        'middleware' => [
            'jwt.verify',
        ],
        'constraint' => [
            'teamId' => '[0-9]+',
        ],
    ],
    [
        'name' => 'datasets',
        'method' => 'post',
        'path' => '/teams/{teamId}/datasets',
        'methodController' => 'TeamDatasetController@store',
        'namespaceController' => 'App\Http\Controllers\Api\V2',
        'middleware' => [
            'jwt.verify',
            'check.access:permissions,datasets.create',
        ],
        'constraint' => [
            'teamId' => '[0-9]+',
        ],
    ],
    [
        'name' => 'datasets',
        'method' => 'put',
        'path' => '/teams/{teamId}/datasets/{id}',
        'methodController' => 'TeamDatasetController@update',
        'namespaceController' => 'App\Http\Controllers\Api\V2',
        'middleware' => [
            'jwt.verify',
            'check.access:permissions,datasets.update',
        ],
        'constraint' => [
            'id' => '[0-9]+',
            'teamId' => '[0-9]+',
        ],
    ],
    [
        'name' => 'datasets',
        'method' => 'patch',
        'path' => '/teams/{teamId}/datasets/{id}',
        'methodController' => 'TeamDatasetController@edit',
        'namespaceController' => 'App\Http\Controllers\Api\V2',
        'middleware' => [
            'jwt.verify',
            'check.access:permissions,datasets.update',
        ],
        'constraint' => [
            'id' => '[0-9]+',
            'teamId' => '[0-9]+',
        ],
    ],
    [
        'name' => 'datasets',
        'method' => 'delete',
        'path' => '/teams/{teamId}/datasets/{id}',
        'methodController' => 'TeamDatasetController@destroy',
        'namespaceController' => 'App\Http\Controllers\Api\V2',
        'middleware' => [
            'jwt.verify',
            'check.access:permissions,datasets.delete',
        ],
        'constraint' => [
            'id' => '[0-9]+',
            'teamId' => '[0-9]+',
        ],
    ],
    [
        'name' => 'form_hydration',
        'method' => 'get',
        'path' => '/teams/{teamId}/form_hydration',
        'methodController' => 'FormHydrationController@show',
        'namespaceController' => 'App\Http\Controllers\Api\V2',
        'middleware' => [
            'jwt.verify',
            'check.access:permissions,datasets.create',
        ],
        'constraint' => [
            'teamId' => '[0-9]+',
        ],
    ],

    // v2 dataset share tokens (collaborative onboarding)
    [
        'name' => 'dataset_share_tokens.index',
        'method' => 'get',
        'path' => '/teams/{teamId}/datasets/share-tokens',
        'methodController' => 'DatasetShareTokenController@index',
        'namespaceController' => 'App\Http\Controllers\Api\V2',
        'middleware' => [
            'jwt.verify',
            'check.access:permissions,datasets.create',
        ],
        'constraint' => [
            'teamId' => '[0-9]+',
        ],
    ],
    [
        'name' => 'dataset_share_tokens.store',
        'method' => 'post',
        'path' => '/teams/{teamId}/datasets/share-tokens',
        'methodController' => 'DatasetShareTokenController@store',
        'namespaceController' => 'App\Http\Controllers\Api\V2',
        'middleware' => [
            'jwt.verify',
            'check.access:permissions,datasets.create',
        ],
        'constraint' => [
            'teamId' => '[0-9]+',
        ],
    ],
    [
        'name' => 'dataset_share_tokens.destroy',
        'method' => 'delete',
        'path' => '/teams/{teamId}/datasets/share-tokens/{id}',
        'methodController' => 'DatasetShareTokenController@destroy',
        'namespaceController' => 'App\Http\Controllers\Api\V2',
        'middleware' => [
            'jwt.verify',
            'check.access:permissions,datasets.create',
        ],
        'constraint' => [
            'id' => '[0-9]+',
            'teamId' => '[0-9]+',
        ],
    ],

    // v2 public collaborative dataset onboarding (accessed via share token, no auth)
    [
        'name' => 'dataset_collab.show',
        'method' => 'get',
        'path' => '/collab/{token}',
        'methodController' => 'DatasetCollabController@show',
        'namespaceController' => 'App\Http\Controllers\Api\V2',
        'middleware' => [],
        'constraint' => [],
    ],
    [
        'name' => 'dataset_collab.update',
        'method' => 'put',
        'path' => '/collab/{token}',
        'methodController' => 'DatasetCollabController@update',
        'namespaceController' => 'App\Http\Controllers\Api\V2',
        'middleware' => [],
        'constraint' => [],
    ],
    [
        'name' => 'dataset_collab.ready',
        'method' => 'patch',
        'path' => '/collab/{token}/ready',
        'methodController' => 'DatasetCollabController@markReadyForReview',
        'namespaceController' => 'App\Http\Controllers\Api\V2',
        'middleware' => [],
        'constraint' => [],
    ],

    // v2 data uses
    [
        'name' => 'durs.get.active',
        'method' => 'get',
        'path' => '/dur',
        'methodController' => 'DurController@indexActive',
        'namespaceController' => 'App\Http\Controllers\Api\V2',
        'middleware' => [],
        'constraint' => [],
    ],
    [
        'name' => 'durs.export',
        'method' => 'get',
        'path' => '/dur/export',
        'methodController' => 'DurController@export',
        'namespaceController' => 'App\Http\Controllers\Api\V2',
        'middleware' => [],
        'constraint' => [],
    ],
    [
        'name' => 'durs.exportTemplate',
        'method' => 'get',
        'path' => '/dur/template',
        'methodController' => 'DurController@exportTemplate',
        'namespaceController' => 'App\Http\Controllers\Api\V2',
        'middleware' => [],
        'constraint' => [],
    ],
    [
        'name' => 'durs.get.one.active',
        'method' => 'get',
        'path' => '/dur/{id}',
        'methodController' => 'DurController@showActive',
        'namespaceController' => 'App\Http\Controllers\Api\V2',
        'middleware' => [],
        'constraint' => [],
    ],

    // v2 team & data uses
    [
        'name' => 'team.durs.indexStatus',
        'method' => 'get',
        'path' => '/teams/{teamId}/dur/status/{status}',
        'methodController' => 'TeamDurController@indexStatus',
        'namespaceController' => 'App\Http\Controllers\Api\V2',
        'middleware' => [
            'jwt.verify',
        ],
        'constraint' => [
            'teamId' => '[0-9]+',
            'status' => 'active|draft|archived'
        ],
    ],
    [
        'name' => 'team.durs.count',
        'method' => 'get',
        'path' => '/teams/{teamId}/dur/count/{field}',
        'methodController' => 'TeamDurController@count',
        'namespaceController' => 'App\Http\Controllers\Api\V2',
        'middleware' => [
            'jwt.verify',
        ],
        'constraint' => [
            'teamId' => '[0-9]+',
            'field' => 'status'
        ],
    ],
    [
        'name' => 'team.durs.get.one',
        'method' => 'get',
        'path' => '/teams/{teamId}/dur/{id}',
        'methodController' => 'TeamDurController@show',
        'namespaceController' => 'App\Http\Controllers\Api\V2',
        'middleware' => [
            'jwt.verify',
        ],
        'constraint' => [
            'teamId' => '[0-9]+',
            'id' => '[0-9]+',
        ],
    ],
    [
        'name' => 'team.durs.create',
        'method' => 'post',
        'path' => '/teams/{teamId}/dur',
        'methodController' => 'TeamDurController@store',
        'namespaceController' => 'App\Http\Controllers\Api\V2',
        'middleware' => [
            'jwt.verify',
            'check.access:permissions,dur.create',
        ],
        'constraint' => [
            'teamId' => '[0-9]+',
        ],
    ],
    [
        'name' => 'team.durs.update',
        'method' => 'put',
        'path' => '/teams/{teamId}/dur/{id}',
        'methodController' => 'TeamDurController@update',
        'namespaceController' => 'App\Http\Controllers\Api\V2',
        'middleware' => [
            'jwt.verify',
            'check.access:permissions,dur.update',
        ],
        'constraint' => [
            'teamId' => '[0-9]+',
            'id' => '[0-9]+',
        ],
    ],
    [
        'name' => 'team.durs.edit',
        'method' => 'patch',
        'path' => '/teams/{teamId}/dur/{id}',
        'methodController' => 'TeamDurController@edit',
        'namespaceController' => 'App\Http\Controllers\Api\V2',
        'middleware' => [
            'jwt.verify',
            'check.access:permissions,dur.update',
        ],
        'constraint' => [
            'teamId' => '[0-9]+',
            'id' => '[0-9]+',
        ],
    ],
    [
        'name' => 'team.durs.delete',
        'method' => 'delete',
        'path' => '/teams/{teamId}/dur/{id}',
        'methodController' => 'TeamDurController@destroy',
        'namespaceController' => 'App\Http\Controllers\Api\V2',
        'middleware' => [
            'jwt.verify',
            'check.access:permissions,dur.delete',
        ],
        'constraint' => [
            'teamId' => '[0-9]+',
            'id' => '[0-9]+',
        ],
    ],

    // publications
    [
        'name' => 'publications.get.active',
        'method' => 'get',
        'path' => '/publications',
        'methodController' => 'PublicationController@indexActive',
        'namespaceController' => 'App\Http\Controllers\Api\V2',
        'middleware' => [],
        'constraint' => [],
    ],

    [
        'name' => 'publications.get.one.active',
        'method' => 'get',
        'path' => '/publications/{id}',
        'methodController' => 'PublicationController@showActive',
        'namespaceController' => 'App\Http\Controllers\Api\V2',
        'middleware' => [],
        'constraint' => [
            'id' => '[0-9]+',
        ],
    ],

    // teams & publications
    [
        'name' => 'team.publications.indexStatus',
        'method' => 'get',
        'path' => '/teams/{teamId}/publications/status/{status}',
        'methodController' => 'TeamPublicationController@indexStatus',
        'namespaceController' => 'App\Http\Controllers\Api\V2',
        'middleware' => ['jwt.verify'],
        'constraint' => [
            'teamId' => '[0-9]+',
            'status' => 'active|draft|archived'
        ],
    ],
    [
        'name' => 'team.publications.count',
        'method' => 'get',
        'path' => '/teams/{teamId}/publications/count/{field}',
        'methodController' => 'TeamPublicationController@count',
        'namespaceController' => 'App\Http\Controllers\Api\V2',
        'middleware' => ['jwt.verify'],
        'constraint' => [
            'teamId' => '[0-9]+',
            'field' => 'status'
        ],
    ],
    [
        'name' => 'team.publications.get.one',
        'method' => 'get',
        'path' => '/teams/{teamId}/publications/{id}',
        'methodController' => 'TeamPublicationController@show',
        'namespaceController' => 'App\Http\Controllers\Api\V2',
        'middleware' => ['jwt.verify'],
        'constraint' => [
            'teamId' => '[0-9]+',
            'id' => '[0-9]+',
        ],
    ],
    [
        'name' => 'team.publications.create',
        'method' => 'post',
        'path' => '/teams/{teamId}/publications',
        'methodController' => 'TeamPublicationController@store',
        'namespaceController' => 'App\Http\Controllers\Api\V2',
        'middleware' => ['jwt.verify'],
        'constraint' => [
            'teamId' => '[0-9]+',
        ],
    ],
    [
        'name' => 'team.publications.update',
        'method' => 'put',
        'path' => '/teams/{teamId}/publications/{id}',
        'methodController' => 'TeamPublicationController@update',
        'namespaceController' => 'App\Http\Controllers\Api\V2',
        'middleware' => ['jwt.verify'],
        'constraint' => [
            'teamId' => '[0-9]+',
            'id' => '[0-9]+',
        ],
    ],
    [
        'name' => 'team.publications.edit',
        'method' => 'patch',
        'path' => '/teams/{teamId}/publications/{id}',
        'methodController' => 'TeamPublicationController@edit',
        'namespaceController' => 'App\Http\Controllers\Api\V2',
        'middleware' => ['jwt.verify'],
        'constraint' => [
            'teamId' => '[0-9]+',
            'id' => '[0-9]+',
        ],
    ],
    [
        'name' => 'team.publications.destroy',
        'method' => 'delete',
        'path' => '/teams/{teamId}/publications/{id}',
        'methodController' => 'TeamPublicationController@destroy',
        'namespaceController' => 'App\Http\Controllers\Api\V2',
        'middleware' => ['jwt.verify'],
        'constraint' => [
            'teamId' => '[0-9]+',
            'id' => '[0-9]+',
        ],
    ],

    // user & publications
    [
        'name' => 'user.publications.indexStatus',
        'method' => 'get',
        'path' => '/users/{userId}/publications/status/{status}',
        'methodController' => 'UserPublicationController@indexStatus',
        'namespaceController' => 'App\Http\Controllers\Api\V2',
        'middleware' => ['jwt.verify'],
        'constraint' => [
            'userId' => '[0-9]+',
            'status' => 'active|draft|archived'
        ],
    ],
    [
        'name' => 'user.publications.count',
        'method' => 'get',
        'path' => '/users/{userId}/publications/count/{field}',
        'methodController' => 'UserPublicationController@count',
        'namespaceController' => 'App\Http\Controllers\Api\V2',
        'middleware' => ['jwt.verify'],
        'constraint' => [
            'userId' => '[0-9]+',
            'field' => 'status'
        ],
    ],
    [
        'name' => 'user.publications.get.one',
        'method' => 'get',
        'path' => '/users/{userId}/publications/{id}',
        'methodController' => 'UserPublicationController@show',
        'namespaceController' => 'App\Http\Controllers\Api\V2',
        'middleware' => ['jwt.verify'],
        'constraint' => [
            'userId' => '[0-9]+',
            'id' => '[0-9]+',
        ],
    ],
    [
        'name' => 'user.publications.create',
        'method' => 'post',
        'path' => '/users/{userId}/publications',
        'methodController' => 'UserPublicationController@store',
        'namespaceController' => 'App\Http\Controllers\Api\V2',
        'middleware' => ['jwt.verify'],
        'constraint' => [
            'userId' => '[0-9]+',
        ],
    ],
    [
        'name' => 'user.publications.update',
        'method' => 'put',
        'path' => '/users/{userId}/publications/{id}',
        'methodController' => 'UserPublicationController@update',
        'namespaceController' => 'App\Http\Controllers\Api\V2',
        'middleware' => ['jwt.verify'],
        'constraint' => [
            'userId' => '[0-9]+',
            'id' => '[0-9]+',
        ],
    ],
    [
        'name' => 'user.publications.edit',
        'method' => 'patch',
        'path' => '/users/{userId}/publications/{id}',
        'methodController' => 'UserPublicationController@edit',
        'namespaceController' => 'App\Http\Controllers\Api\V2',
        'middleware' => ['jwt.verify'],
        'constraint' => [
            'userId' => '[0-9]+',
            'id' => '[0-9]+',
        ],
    ],
    [
        'name' => 'user.publications.destroy',
        'method' => 'delete',
        'path' => '/users/{userId}/publications/{id}',
        'methodController' => 'UserPublicationController@destroy',
        'namespaceController' => 'App\Http\Controllers\Api\V2',
        'middleware' => ['jwt.verify'],
        'constraint' => [
            'userId' => '[0-9]+',
            'id' => '[0-9]+',
        ],
    ],

    // tools
    [
        'name' => 'tools.get.active',
        'method' => 'get',
        'path' => '/tools',
        'methodController' => 'ToolController@indexActive',
        'namespaceController' => 'App\Http\Controllers\Api\V2',
        'middleware' => [],
        'constraint' => [],
    ],
    [
        'name' => 'tools.get.one.active',
        'method' => 'get',
        'path' => '/tools/{id}',
        'methodController' => 'ToolController@showActive',
        'namespaceController' => 'App\Http\Controllers\Api\V2',
        'middleware' => [],
        'constraint' => [
            'id' => '[0-9]+',
        ],
    ],

    // teams & tools
    [
        'name' => 'team.tools.indexStatus',
        'method' => 'get',
        'path' => '/teams/{teamId}/tools/status/{status}',
        'methodController' => 'TeamToolController@indexStatus',
        'namespaceController' => 'App\Http\Controllers\Api\V2',
        'middleware' => ['jwt.verify'],
        'constraint' => [
            'teamId' => '[0-9]+',
            'status' => 'active|draft|archived'
        ],
    ],
    [
        'name' => 'team.tools.count',
        'method' => 'get',
        'path' => '/teams/{teamId}/tools/count/{field}',
        'methodController' => 'TeamToolController@count',
        'namespaceController' => 'App\Http\Controllers\Api\V2',
        'middleware' => [
            'jwt.verify',
        ],
        'constraint' => [
            'teamId' => '[0-9]+',
            'field' => 'status',
        ],
    ],
    [
        'name' => 'team.tools.get.one',
        'method' => 'get',
        'path' => '/teams/{teamId}/tools/{id}',
        'methodController' => 'TeamToolController@show',
        'namespaceController' => 'App\Http\Controllers\Api\V2',
        'middleware' => ['jwt.verify'],
        'constraint' => [
            'teamId' => '[0-9]+',
            'id' => '[0-9]+',
        ],
    ],
    [
        'name' => 'team.tools.create',
        'method' => 'post',
        'path' => '/teams/{teamId}/tools',
        'methodController' => 'TeamToolController@store',
        'namespaceController' => 'App\Http\Controllers\Api\V2',
        'middleware' => [
            'jwt.verify',
            'check.access:permissions,tools.create',
        ],
        'constraint' => [
            'teamId' => '[0-9]+',
        ],
    ],
    [
        'name' => 'team.tools.update',
        'method' => 'put',
        'path' => '/teams/{teamId}/tools/{id}',
        'methodController' => 'TeamToolController@update',
        'namespaceController' => 'App\Http\Controllers\Api\V2',
        'middleware' => [
            'jwt.verify',
            'check.access:permissions,tools.update',
        ],
        'constraint' => [
            'teamId' => '[0-9]+',
            'id' => '[0-9]+',
        ],
    ],
    [
        'name' => 'team.tools.edit',
        'method' => 'patch',
        'path' => '/teams/{teamId}/tools/{id}',
        'methodController' => 'TeamToolController@edit',
        'namespaceController' => 'App\Http\Controllers\Api\V2',
        'middleware' => [
            'jwt.verify',
            'check.access:permissions,tools.update',
        ],
        'constraint' => [
            'teamId' => '[0-9]+',
            'id' => '[0-9]+',
        ],
    ],
    [
        'name' => 'team.tools.destroy',
        'method' => 'delete',
        'path' => '/teams/{teamId}/tools/{id}',
        'methodController' => 'TeamToolController@destroy',
        'namespaceController' => 'App\Http\Controllers\Api\V2',
        'middleware' => [
            'jwt.verify',
            'check.access:permissions,tools.delete',
        ],
        'constraint' => [
            'teamId' => '[0-9]+',
            'id' => '[0-9]+',
        ],
    ],


    // users & tools
    [
        'name' => 'user.tools.indexStatus',
        'method' => 'get',
        'path' => '/users/{userId}/tools/status/{status}',
        'methodController' => 'UserToolController@indexStatus',
        'namespaceController' => 'App\Http\Controllers\Api\V2',
        'middleware' => ['jwt.verify'],
        'constraint' => [
            'userId' => '[0-9]+',
            'status' => 'active|draft|archived'
        ],
    ],
        [
        'name' => 'user.tools.get.count',
        'method' => 'get',
        'path' => '/users/{userId}/tools/count/{field}',
        'methodController' => 'UserToolController@count',
        'namespaceController' => 'App\Http\Controllers\Api\V2',
        'middleware' => [
            'jwt.verify',
        ],
        'constraint' => [
            'userId' => '[0-9]+',
            'field' => 'status',
        ],
    ],
    [
        'name' => 'user.tools.get.one',
        'method' => 'get',
        'path' => '/users/{userId}/tools/{id}',
        'methodController' => 'UserToolController@show',
        'namespaceController' => 'App\Http\Controllers\Api\V2',
        'middleware' => ['jwt.verify'],
        'constraint' => [
            'userId' => '[0-9]+',
            'id' => '[0-9]+',
        ],
    ],
    [
        'name' => 'user.tools.create',
        'method' => 'post',
        'path' => '/users/{userId}/tools',
        'methodController' => 'UserToolController@store',
        'namespaceController' => 'App\Http\Controllers\Api\V2',
        'middleware' => ['jwt.verify'],
        'constraint' => [
            'userId' => '[0-9]+',
        ],
    ],
    [
        'name' => 'user.tools.update',
        'method' => 'put',
        'path' => '/users/{userId}/tools/{id}',
        'methodController' => 'UserToolController@update',
        'namespaceController' => 'App\Http\Controllers\Api\V2',
        'middleware' => ['jwt.verify'],
        'constraint' => [
            'userId' => '[0-9]+',
            'id' => '[0-9]+',
        ],
    ],
    [
        'name' => 'user.tools.edit',
        'method' => 'patch',
        'path' => '/users/{userId}/tools/{id}',
        'methodController' => 'UserToolController@edit',
        'namespaceController' => 'App\Http\Controllers\Api\V2',
        'middleware' => ['jwt.verify'],
        'constraint' => [
            'userId' => '[0-9]+',
            'id' => '[0-9]+',
        ],
    ],
    [
        'name' => 'user.tools.destroy',
        'method' => 'delete',
        'path' => '/users/{userId}/tools/{id}',
        'methodController' => 'UserToolController@destroy',
        'namespaceController' => 'App\Http\Controllers\Api\V2',
        'middleware' => ['jwt.verify'],
        'constraint' => [
            'userId' => '[0-9]+',
            'id' => '[0-9]+',
        ],
    ],

     // Data Custodian Networks
    [
        'name' => 'admin_data_custodian_networks.get',
        'method' => 'get',
        'path' => '/admin/data_custodian_networks',
        'methodController' => 'DataCustodianNetworksController@adminIndex',
        'namespaceController' => 'App\Http\Controllers\Api\V2',
        'middleware' => [
            'jwt.verify',
            'check.access:roles,hdruk.superadmin',
        ],
        'constraint' => [],
    ],
    [
        'name' => 'data_custodian_networks.get',
        'method' => 'get',
        'path' => '/data_custodian_networks',
        'methodController' => 'DataCustodianNetworksController@index',
        'namespaceController' => 'App\Http\Controllers\Api\V2',
        'middleware' => [],
        'constraint' => [],
    ],
    [
        'name' => 'data_custodian_networks.get.one',
        'method' => 'get',
        'path' => '/data_custodian_networks/{id}',
        'methodController' => 'DataCustodianNetworksController@show',
        'namespaceController' => 'App\Http\Controllers\Api\V2',
        'middleware' => [],
        'constraint' => [
            'id' => '[0-9]+',
        ],
    ],
    [
        'name' => 'data_custodian_networks.get.one.custodianssummary',
        'method' => 'get',
        'path' => '/data_custodian_networks/{id}/custodians_summary',
        'methodController' => 'DataCustodianNetworksController@showCustodiansSummary',
        'namespaceController' => 'App\Http\Controllers\Api\V2',
        'middleware' => [],
        'constraint' => [
            'id' => '[0-9]+',
        ],
    ],
     [
        'name' => 'data_custodian_networks.get.one.datasetssummary',
        'method' => 'get',
        'path' => '/data_custodian_networks/{id}/datasets_summary',
        'methodController' => 'DataCustodianNetworksController@showDatasetsSummary',
        'namespaceController' => 'App\Http\Controllers\Api\V2',
        'middleware' => [],
        'constraint' => [
            'id' => '[0-9]+',
        ],
    ],
    [
        'name' => 'data_custodian_networks.get.one.entitiessummary',
        'method' => 'get',
        'path' => '/data_custodian_networks/{id}/entities_summary',
        'methodController' => 'DataCustodianNetworksController@showEntitiesSummary',
        'namespaceController' => 'App\Http\Controllers\Api\V2',
        'middleware' => [],
        'constraint' => [
            'id' => '[0-9]+',
        ],
    ],
    [
        'name' => 'data_custodian_networks.get.one.info',
        'method' => 'get',
        'path' => '/data_custodian_networks/{id}/info',
        'methodController' => 'DataCustodianNetworksController@showInfoSummary',
        'namespaceController' => 'App\Http\Controllers\Api\V2',
        'middleware' => [],
        'constraint' => [
            'id' => '[0-9]+',
        ],
    ],
    [
        'name' => 'data_custodian_networks.create',
        'method' => 'post',
        'path' => '/data_custodian_networks',
        'methodController' => 'DataCustodianNetworksController@store',
        'namespaceController' => 'App\Http\Controllers\Api\V2',
        'middleware' => [
            'jwt.verify',
            'check.access:roles,hdruk.superadmin',
        ],
        'constraint' => [],
    ],
    [
        'name' => 'data_custodian_networks.update',
        'method' => 'put',
        'path' => '/data_custodian_networks/{id}',
        'methodController' => 'DataCustodianNetworksController@update',
        'namespaceController' => 'App\Http\Controllers\Api\V2',
        'middleware' => [
            'jwt.verify',
            'check.access:roles,hdruk.superadmin',
        ],
        'constraint' => [
            'id' => '[0-9]+',
        ],
    ],
    [
        'name' => 'data_custodian_networks.edit',
        'method' => 'patch',
        'path' => '/data_custodian_networks/{id}',
        'methodController' => 'DataCustodianNetworksController@edit',
        'namespaceController' => 'App\Http\Controllers\Api\V2',
        'middleware' => [
            'jwt.verify',
            'check.access:roles,hdruk.superadmin',
        ],
        'constraint' => [
            'id' => '[0-9]+',
        ],
    ],
    [
        'name' => 'data_custodian_networks.destroy',
        'method' => 'delete',
        'path' => '/data_custodian_networks/{id}',
        'methodController' => 'DataCustodianNetworksController@destroy',
        'namespaceController' => 'App\Http\Controllers\Api\V2',
        'middleware' => [
            'jwt.verify',
            'check.access:roles,hdruk.superadmin',
        ],
        'constraint' => [
            'id' => '[0-9]+',
        ],
    ],

    // key metrics
    [
        'name' => 'key_metrics.get',
        'method' => 'get',
        'path' => '/metrics',
        'methodController' => 'KeyMetricController@index',
        'namespaceController' => 'App\Http\Controllers\Api\V2',
        'middleware' => [],
        'constraint' => [],
    ],

    // nightly dataset tests
    [
        'name' => 'nightly_dataset_tests.get',
        'method' => 'get',
        'path' => '/nightly_dataset_tests',
        'methodController' => 'NightlyDatasetTestController@index',
        'namespaceController' => 'App\Http\Controllers\Api\V2',
        'middleware' => [
            'jwt.verify',
            'check.access:roles,hdruk.superadmin',
        ],
        'constraint' => [],
    ],

    // nightly dataset link check
    [
        'name' => 'dataset_link_check_results.get',
        'method' => 'get',
        'path' => '/dataset_link_check_results',
        'methodController' => 'DatasetLinkCheckResultController@index',
        'namespaceController' => 'App\Http\Controllers\Api\V2',
        'middleware' => [
            'jwt.verify',
            'check.access:roles,hdruk.superadmin',
        ],
        'constraint' => [],
    ],

    // revoke every issued token (admin kill-switch)
    [
        'name' => 'admin.tokens.revoke_all',
        'method' => 'post',
        'path' => '/admin/tokens/revoke_all',
        'methodController' => 'TokenRevocationController@revokeAll',
        'namespaceController' => 'App\Http\Controllers\Api\V2',
        'middleware' => [
            'jwt.verify',
            'check.access:roles,hdruk.superadmin',
        ],
        'constraint' => [],
    ],

    // SearchAggregator
    [
        'name' => 'search_agg.post',
        'method' => 'post',
        'path' => '/search/aggregation',
        'methodController' => 'SearchController@search',
        'namespaceController' => 'App\Http\Controllers\Api\V2',
        'middleware' => [],
        'constraint' => [],
    ],
    [
        'name' => 'search_agg_results.get',
        'method' => 'get',
        'path' => '/search/aggregation/results/{token}',
        'methodController' => 'SearchController@searchResults',
        'namespaceController' => 'App\Http\Controllers\Api\V2',
        'middleware' => [],
        'constraint' => [],
    ],
    [
        'name' => 'search_export.post',
        'method' => 'post',
        'path' => '/search/{type}/export',
        'methodController' => 'SearchExportController@export',
        'namespaceController' => 'App\Http\Controllers\Api\V2',
        'middleware' => [],
        'constraint' => [
            'type' => 'datasets|dur|tools',
        ],
    ],
    [
        'name' => 'search_similar_datasets.post',
        'method' => 'post',
        'path' => '/search/similar/datasets',
        'methodController' => 'SimilarDatasetsController@search',
        'namespaceController' => 'App\Http\Controllers\Api\V2',
        'middleware' => [],
        'constraint' => [],
    ],
    [
        'name' => 'search_variables.post',
        'method' => 'post',
        'path' => '/search/variables',
        'methodController' => 'VariableSearchController@search',
        'namespaceController' => 'App\Http\Controllers\Api\V2',
        'middleware' => [],
        'constraint' => [],
    ],

];
