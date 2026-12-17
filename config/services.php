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

    /*
    |--------------------------------------------------------------------------
    | TIS funnel (the digital diagnostic of tecnoinnsoft.com)
    |--------------------------------------------------------------------------
    |
    | The plugin `tis-funnel-plugin` signs every event it sends to the CRM
    | with an HMAC-SHA256 of the payload, using this secret (in the plugin
    | it is the setting `crm_webhook_secreto`). The CRM verifies the
    | signature before it accepts an event: without it, nobody can make the
    | CRM believe that a company registered for the diagnostic.
    |
    */

    'tis' => [
        'webhook_secret' => env('TIS_WEBHOOK_SECRET'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Mercury (el broker de identidad)
    |--------------------------------------------------------------------------
    |
    | Secreto compartido con Mercury para el canje de token por asercion de
    | servicio: Mercury ya valido el JWT del usuario y le pide al CRM un
    | token Sanctum DE ESE usuario, sin password (el broker nunca tuvo la
    | password: la tiene el navegador).
    |
    | Es un secreto entre dos servidores, no una API key de entidad: con una
    | API key de entidad cualquier cliente podria pedir un token por otro
    | usuario. Con este secreto solo Mercury puede afirmar una identidad.
    |
    */

    'mercurio' => [
        'api_key' => env('MERCURIO_API_KEY'),
    ],

];
