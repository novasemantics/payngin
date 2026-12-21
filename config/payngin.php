<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | HTTP Client
    |--------------------------------------------------------------------------
    */
    'http' => [
        'timeout' => (int) env('PAYNGIN_HTTP_TIMEOUT', 15),
        'connect_timeout' => (int) env('PAYNGIN_HTTP_CONNECT_TIMEOUT', 5),
    ],

    /*
    |--------------------------------------------------------------------------
    | Gateways
    |--------------------------------------------------------------------------
    |
    | Each driver validates its own required keys when resolved. There is no
    | currency key here: every payment provides its currency via PaymentRequest.
    |
    */
    'drivers' => [

        'esewa' => [
            // Allowed values: sandbox (default) or live.
            'environment' => env('ESEWA_ENVIRONMENT', 'sandbox'),
            'product_code' => env('ESEWA_PRODUCT_CODE'),
            'secret_key' => env('ESEWA_SECRET_KEY'),
            // Optional endpoint overrides. When null, sandbox/live defaults are used.
            'form_url' => env('ESEWA_FORM_URL'),
            'status_url' => env('ESEWA_STATUS_URL'),
        ],

        'khalti' => [
            // Allowed values: sandbox (default) or live.
            'environment' => env('KHALTI_ENVIRONMENT', 'sandbox'),
            'secret_key' => env('KHALTI_SECRET_KEY'),
            'website_url' => env('PAYNGIN_WEBSITE_URL', env('APP_URL')),
            'base_url' => env('KHALTI_BASE_URL'),
            'min_amount_minor_units' => 1000,
        ],

        'fonepay' => [
            // Allowed values: sandbox (default) or live.
            'environment' => env('FONEPAY_ENVIRONMENT', 'sandbox'),
            'merchant_code' => env('FONEPAY_MERCHANT_CODE'),
            'secret_key' => env('FONEPAY_SECRET_KEY'),
            'username' => env('FONEPAY_USERNAME'),
            'password' => env('FONEPAY_PASSWORD'),
            'client_api_base_url' => env('FONEPAY_CLIENT_API_BASE_URL'),
            'merchant_api_base_url' => env('FONEPAY_MERCHANT_API_BASE_URL'),
            // Allowed values: auto (default), txn_verification or legacy.
            'verification_mode' => env('FONEPAY_VERIFICATION_MODE', 'auto'),
        ],

        'connectips' => [
            // Allowed values: sandbox (default) or live.
            'environment' => env('CONNECTIPS_ENVIRONMENT', 'sandbox'),
            // Sandbox defaults to https://uat.connectips.com when null; live requires an explicit URL (https://login.connectips.com).
            'base_url' => env('CONNECTIPS_BASE_URL'),
            'merchant_id' => env('CONNECTIPS_MERCHANT_ID'),
            'app_id' => env('CONNECTIPS_APP_ID'),
            'app_name' => env('CONNECTIPS_APP_NAME'),
            'password' => env('CONNECTIPS_PASSWORD'),
            'certificate_path' => env('CONNECTIPS_PFX_PATH'),
            'certificate_password' => env('CONNECTIPS_PFX_PASSWORD'),
            'private_key_path' => env('CONNECTIPS_PRIVATE_KEY_PATH'),
        ],

        'stripe' => [
            // Stripe test/live mode is selected by the secret key prefix (sk_test_ / sk_live_).
            'secret_key' => env('STRIPE_SECRET_KEY', env('STRIPE_SECRET')),
            'base_url' => env('STRIPE_BASE_URL'),
        ],

    ],

];
