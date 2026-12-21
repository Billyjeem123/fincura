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

    'paystack'=>[
        'base_url'=> getenv('PAYSTACK_BASE_URL'),
        'pk'=> getenv('PAYSTACK_PK'),
        'sk'=> getenv('PAYSTACK_SK'),
        'call_back' => getenv('PAYSTACK_CALLBACK'),
        'webhook_secret' => getenv('PAYSTACK_WEBHOOK_SECRET'),
        'timeout' => 60
    ],


    'dojah' => [
        'base_url' => env('DOJAH_BASE_URL', 'https://your-bvn-service-url.com'),
        'app_id' => env('DOJAH_APP_ID'),
        'secret_key' => env('DOJAH_SEC_KEY'),
        'public_key' => env('DOJAH_PUB_KEY'),
    ],

    'eversend' => [
            'base_url' => env('EVERSEND_BASE_URL', 'https://api.eversend.co/v1'),
            'api_key' => env('EVERSEND_API_KEY'),
            'client_id' => env('EVERSEND_CLIENT_ID'),
            'client_secret' => env('EVERSEND_CLIENT_SECRET'),
            'secret_key' => env('EVERSEND_SECRET'),
    ],


    'betting_site' => [
        'secret_key' => env('NC_SECRET_KEY'),
        'pin' => env('NC_PIN'),
        'base_url' =>  env('NC_BASE_URL')
    ],

    'fcm' => [
    'key' => env('FCM_SERVER_KEY'),

        ],

        'nomba' => [
            'base_url' => env('NOMBA_BASE_URL'),
            'client_id' => env('NOMBA_CLIENT_ID'),
            'client_secret' => env('NOMBA_CLIENT_SECRET'),
            'account_id' => env('NOMBA_ACCOUNT_ID'),
             'webhook_secret' => env('NOMBA_WEBHOOK_SECRET'),

        ],

    'redbiller' => [
        'base_url' => env('REDBILLER_BASEURL'),
        'public_key' => env('REDBILLER_PUBLIC_KEY'),
        'call_back' => env('REDBILLER_CALLBACK_URL'),
        'private_key' => env('REDBILLER_PRIVATE_KEY'),
        'auth_hook' => env('REDBILLER_AUTHENTICATION_HOOK'),

    ],

    'ziropay' => [
        'base_url'    => env('ZIROPAY_BASE_URL', 'https://ziiropay.com/api'),
        'secret'      => env('ZIROPAY_PRIVATE_KEY'),
        'public_key'  => env('ZIROPAY_PUBLIC_KEY'),
        'webhook_url' => env('ZIROPAY_WEBHOOK_URL'),
        'webhook_secret' => env('STROWALLET_WEBHOOK_SECRET'),
        'vip_key'    => env('ZIROPAY_VIP_KEY'),
        'mode' => env('STROWALLET_MODE', 'live'),
    ],


    'strollwallet' => [
        'base_url'    => env('STROLLWALLET_BASE_URL', 'https://strowallet.com/api'),
        'secret'      => env('STROLLWALLET_PRIVATE_KEY'),
        'public_key'  => env('STROLLWALLET_PUBLIC_KEY'),
        'mode' => env('STROWALLET_MODE', 'live'),
        'webhook_url' => env('STROWALLET_WEBHOOK_URL'),
    ],

    'vtpass' => [
        'base_url'       => env('VTPASS_BASE_URL', 'https://vtpass.com/api/'),
        'username'       => env('VTPASS_USERNAME'),
        'password'       => env('VTPASS_PASSWORD'),
        'webhook_secret' => env('VTPASS_WEBHOOK_SECRET'),
    ],

    'ncwallet' => [
        'public_key' => env('NC_WALLET_PUBLIC_KEY'),
        'secret_key' => env('NC_WALLET_SECRET_KEY'),
        'pin'        => env('NC_WALLET_PIN'),
        'base_url'   => env('NC_BASE_URL', 'https://ncwallet.africa/api/v1'),
    ],



    'wakanow' => [
        'base_url' => env('WAKANOW_BASE_URL'),
        'username' => env('WAKANOW_USERNAME'),
        'password' => env('WAKANOW_PASSWORD'),
    ],


    'sotel' => [
        'base_url' => env('SOTEL_BASE_URL', 'https://BASE_URL'),
        'api_key' => env('SOTEL_LIVE_API_KEY'),
        'timeout' => env('SOTEL_TIMEOUT', 30),
    ],

    'nine_psb' => [
        'base_url' => env('NINE_PSB_BASE_URL',),
        'username' => env('NINE_PSB_USERNAME'),
        'password' => env('NINE_PSB_PASSWORD'),
        'client_id' => env('NINE_PSB_CLIENT_ID'),
        'client_secret' => env('NINE_PSB_CLIENT_SECRET'),
        'default_number' => env('NINE_PSB_DEFAULT_ACCOUNT'),
    ],

    'safehaven_api' => [
        'base_url' => env('SAFEHAVEN_BASE_URL'),
        'client_id' => env('SAFEHAVEN_CLIENT_ID'),
        'private_key' => env('SAFEHAVEN_PRIVATE_KEY'),
        'default_account' =>env('SAFEHAVEN_DEFAULT_ACCOUNT'),
        'callback_url' => env('SAFEHAVEN_CALLBACK_URL'),
         'webhook_secret' => env('SAFEHAVEN_WEBHOOK_SECRET'),
        'should_sweep' => env('SAFEHAVEN_SWEEP_REVENUE', false),
    ],

];
