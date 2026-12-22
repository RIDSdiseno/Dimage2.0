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

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'odonto3d' => [
        'api_key'          => env('ODONTO3D_API_KEY'),
        'webhook_secret'   => env('ODONTO3D_WEBHOOK_SECRET'),
        'patient_salt'     => env('ODONTO3D_PATIENT_SALT'),
        'base_url'         => env('ODONTO3D_BASE_URL', 'https://app.odonto3d.cl/api/partners/dimage/v1'),
        // Activar solo cuando Odonto3D confirme que el campo está habilitado en producción
        'send_center_id'   => env('ODONTO3D_SEND_CENTER_ID', false),
    ],

];
