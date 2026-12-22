<?php

use App\OpenApi\DescribeOperation;
use Dedoc\Scramble\Http\Middleware\RestrictedDocsAccess;

/*
| The API docs page: /docs/api and /docs/api.json, generated from the routes and controllers.
| Only the settings that differ from the package's defaults (vendor/dedoc/scramble/config).
*/

return [
    'info' => [
        'version' => '0.1.0',
        'description' => (string) file_get_contents(resource_path('docs/api.md')),
    ],

    'ui' => [
        'title' => 'ShopLite API',
    ],

    // Would otherwise follow APP_DEBUG.
    'dev_tools' => [
        'enabled' => false,
    ],

    'renderers' => [
        'elements' => [
            // Our own view: it pins the viewer's files from the CDN with integrity hashes.
            'view' => 'api-docs',
            // The viewer is third-party code on the API's own origin; it only shows the document
            // and sends no requests with the visitor's session.
            'hideTryIt' => true,
            'layout' => 'responsive',
            'router' => 'hash',
        ],
    ],

    // Answers 403 unless APP_ENV is local (no `viewApiDocs` Gate is defined).
    'middleware' => [
        RestrictedDocsAccess::class,
    ],

    'extensions' => [
        DescribeOperation::class,
    ],
];
