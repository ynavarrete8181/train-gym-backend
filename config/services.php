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

    'azure' => [
        'tenant_id' => env('AZURE_TENANT_ID'),
        'client_id_outlook_graph' => env('AZURE_CLIENT_ID_OUTLOOK_GRAPH'),
        'client_secret_outlook_graph' => env('AZURE_CLIENT_SECRET_OUTLOOK_GRAPH'),
        'scope' => env('AZURE_SCOPE', 'https://graph.microsoft.com/.default'),
        'outlook_sender' => env('REVIVE_MAIL_SENDER', env('AZURE_OUTLOOK_SENDER')),
    ],

    'gmail_api' => [
        'client_id' => env('GMAIL_OAUTH_CLIENT_ID'),
        'client_secret' => env('GMAIL_OAUTH_CLIENT_SECRET'),
        'refresh_token' => env('GMAIL_OAUTH_REFRESH_TOKEN'),
        'sender' => env('GMAIL_SENDER', 'ynavarrete8181@gmail.com'),
    ],

    'revive_mail' => [
        // Nombre que ven las personas en los correos; no depende de APP_NAME (en Railway decía «Laravel»).
        'nombre' => env('REVIVE_CORREO_NOMBRE', 'Revive'),
        'transport' => env('REVIVE_CORREO_TRANSPORT', 'GRAPH'),
        // Solo en el .env local: activa el desvío y fija la dirección que recibe todos los correos.
        'modo_desarrollo' => (bool) env('REVIVE_CORREO_MODO_DESARROLLO', false),
        'redirigir_a' => env('REVIVE_CORREO_REDIRIGIR_A'),
    ],

    'notificaciones' => [
        'timezone' => env('NOTIFICACIONES_TIMEZONE', 'America/Guayaquil'),
        'frontend_url' => env('FRONTEND_URL', 'http://localhost:5173'),
        'activacion_horas' => env('USER_ACTIVATION_HOURS', 48),
    ],

];
