<?php

return [

    'external' => [
        'access_token' => env('API_ACCESS_TOKEN'),
        'secret_token' => env('API_SECRET_ACCESS_TOKEN'),
        'partner_token' => env('API_PARTNER_TOKEN'),
        'api_url' => env('URL_API_EXTERNAL'),
    ],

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
        'token' => env('POSTMARK_TOKEN'),
    ],

    'resend' => [
        'key' => env('RESEND_KEY'),
    ],

    'support_widget' => [
        'identity_secret' => env('WIDGET_USER_IDENTITY_SECRET'),
        'support_api_token' => env('SUPPORT_API_TOKEN'),
        'system_name' => env('SUPPORT_SYSTEM_NAME', 'Linea Producao'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

];
