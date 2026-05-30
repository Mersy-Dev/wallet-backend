<?php

return [

    'mailgun' => [
        'domain'   => env('MAILGUN_DOMAIN'),
        'secret'   => env('MAILGUN_SECRET'),
        'endpoint' => env('MAILGUN_ENDPOINT', 'api.mailgun.net'),
        'scheme'   => 'https',
    ],

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key'    => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Paystack
    |--------------------------------------------------------------------------
    */
    'paystack' => [
        'secret_key'  => env('PAYSTACK_SECRET_KEY'),
        'public_key'  => env('PAYSTACK_PUBLIC_KEY'),
        'payment_url' => env('PAYSTACK_PAYMENT_URL', 'https://api.paystack.co'),
    ],

    /*
    |--------------------------------------------------------------------------
    | VTpass (Bill Payments)
    |--------------------------------------------------------------------------
    */
    'vtpass' => [
        'api_key'    => env('VTPASS_API_KEY'),
        'public_key' => env('VTPASS_PUBLIC_KEY'),
        'secret_key' => env('VTPASS_SECRET_KEY'),
        'base_url'   => env('VTPASS_BASE_URL', 'https://sandbox.vtpass.com/api'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Termii (SMS / OTP)
    |--------------------------------------------------------------------------
    */
    'termii' => [
        'api_key'   => env('TERMII_API_KEY'),
        'sender_id' => env('TERMII_SENDER_ID', 'WalletApp'),
        'base_url'  => env('TERMII_BASE_URL', 'https://api.ng.termii.com/api'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Resend (Email)
    |--------------------------------------------------------------------------
    */
    'resend' => [
        'api_key' => env('RESEND_API_KEY'),
    ],

];