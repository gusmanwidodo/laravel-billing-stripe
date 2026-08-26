<?php

declare(strict_types=1);

return [
    /*
    | Stripe secret key (sk_...) used for API calls, and the webhook signing
    | secret (whsec_...) used to verify Stripe-Signature headers.
    */
    'secret_key' => env('STRIPE_SECRET_KEY', ''),
    'webhook_secret' => env('STRIPE_WEBHOOK_SECRET', ''),

    /*
    | Success/cancel URLs for Checkout Sessions. Override per-charge via options.
    */
    'success_url' => env('STRIPE_SUCCESS_URL', 'https://example.com/billing/success'),
    'cancel_url' => env('STRIPE_CANCEL_URL', 'https://example.com/billing/cancel'),

    /*
    | Register this provider as the billing default provider on boot.
    */
    'as_default' => (bool) env('STRIPE_AS_DEFAULT', false),

    /*
    | Tolerance (seconds) for the Stripe-Signature timestamp, to reject replays.
    */
    'signature_tolerance' => (int) env('STRIPE_SIGNATURE_TOLERANCE', 300),
];
