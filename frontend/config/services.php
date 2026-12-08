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
        'scheme' => 'https',
    ],

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    // Sleutel voor de inkomende webhooks.
    'webhook' => [
        'api_key' => env('WEBHOOK_API_KEY'),
    ],

    'quickscan' => [
        'url' => env('API_URL'),
        'api_key' => env('AI_API_KEY'),
        'cf_access_client_id' => env('QUICKSCAN_CF_ACCESS_CLIENT_ID'),
        'cf_access_client_secret' => env('QUICKSCAN_CF_ACCESS_CLIENT_SECRET'),
        // Seconden tussen twee poll-aanroepen van een adviesopdracht.
        'poll_seconds' => 5,
        // Alleen terugval: het standaardmodel staat in de instelling llm.model.
        'model' => env('QUICKSCAN_MODEL', 'gemma4:e4b'),
        // Ontbrekende regeldata automatisch opnieuw ophalen: standaard op productie en staging.
        'schedule_application_file_checks' => filter_var(
            env('SCHEDULE_APPLICATION_FILE_CHECKS', in_array(env('APP_ENV', 'production'), ['production', 'staging'], true)),
            FILTER_VALIDATE_BOOLEAN,
        ),
        // Aantal herstel-jobs per run (elke 15 minuten); de bron wordt hier niet mee overbelast.
        'file_check_limit' => (int) env('APPLICATION_FILE_CHECK_LIMIT', 3),
    ],

    // Synchronisatie met een zaaksysteem; staat uit zolang er geen koppeling is.
    'zaaksysteem' => [
        'enabled' => env('ZAAKSYSTEEM_ENABLED', false),
    ],

    // Map onder storage/app voor de opgeslagen aanvraagbestanden.
    'aanvragen' => [
        'map' => env('AANVRAGEN_MAP', 'aanvragen'),
    ],

];
