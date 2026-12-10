<?php

return [
    // A secret key. Both environments issue keys that look alike, so the environment is set on its own.
    'api_key' => env('NUVION_API_KEY'),

    // 'sandbox' or 'production'. There is no default on purpose.
    'environment' => env('NUVION_ENVIRONMENT'),

    // The whole secret of your webhook endpoint, including its nv_wsk_ prefix.
    'webhook_secret' => env('NUVION_WEBHOOK_SECRET'),

    'webhook_path' => 'nuvion/webhook',

    // The account that receives each currency. Add the currencies you take.
    'accounts' => [
        'GBP' => env('NUVION_ACCOUNT_GBP'),
        'EUR' => env('NUVION_ACCOUNT_EUR'),
        'USD' => env('NUVION_ACCOUNT_USD'),
        'NGN' => env('NUVION_ACCOUNT_NGN'),
    ],

    // An unpaid bank transfer is marked expired after this long. A deposit that arrives later, within 7 days of the
    // payment being created, still pays it.
    'transfer_expire_hours' => 72,
];
