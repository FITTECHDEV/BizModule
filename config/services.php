<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'mailgun' => [
        'domain' => env('MAILGUN_DOMAIN'),
        'secret' => env('MAILGUN_SECRET'),
        'endpoint' => env('MAILGUN_ENDPOINT', 'api.mailgun.net'),
    ],

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'azure' => [
        'client_id' => env('AZURE_CLIENT_ID'),
        'client_secret' => env('AZURE_CLIENT_SECRET'),
        'redirect' => env('AZURE_REDIRECT_URI'),
        'tenant' => env('AZURE_TENANT_ID', 'common'), // Optional, use 'common' for multi-tenant or specific tenant ID
    ],

    'dbinvoices' => [
        'base_url' => env('DBINVOICES_BASE_URL', 'https://dbinvoices.com'),
        'api_key' => env('DBINVOICES_API_KEY'),
    ],

    'odoo' => [
        'api_key' => env('ODOO_API_KEY'),
        'jobs_key' => env('ODOO_JOBS_KEY'), // <- new
        'webhook_url' => env('ODOO_WEBHOOK_URL', 'https://erpuat.freightintime.net'),
        'webhook_key' => env('ODOO_WEBHOOK_KEY'),
    ],

    'scm' => [
        'connection' => env('SCM_DB_CONNECTION', 'sqlsrv'),
        'entity_procedure' => env('SCM_ENTITY_PROCEDURE', 'dbo.sp_Odoo_SCM_EntityCreation'),
    ],
];
