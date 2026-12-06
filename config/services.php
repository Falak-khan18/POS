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

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    // Shared secret for POST /webhooks/leads. Unset closes the endpoint.
    'leads' => [
        'webhook_token' => env('LEADS_WEBHOOK_TOKEN'),
    ],

    // Reading leads straight from the page's Meta lead forms (leads:pull-meta).
    // With either of the first two unset, nothing is scheduled.
    'meta' => [
        'page_id' => env('META_PAGE_ID'),
        'token' => env('META_LEADS_TOKEN'),
        'graph_version' => env('META_GRAPH_VERSION', 'v24.0'),

        // Sending Won / Closed back to Meta (leads:report-meta). The dataset is
        // the Pixel / dataset id in Events Manager; with it unset nothing is
        // sent. The token falls back to META_LEADS_TOKEN when not given.
        'dataset_id' => env('META_DATASET_ID'),
        'capi_token' => env('META_CAPI_TOKEN'),
        'crm_name' => env('META_CRM_NAME', 'BBT POS'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

];
