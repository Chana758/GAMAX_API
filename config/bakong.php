<?php

/*
|--------------------------------------------------------------------------
| Bakong (National Bank of Cambodia): KHQR payments confirmed automatically
|--------------------------------------------------------------------------
| Each KHQR order gets its own QR with the exact amount and the order number.
| The shop asks the Bakong Open API whether that QR was paid (by its MD5) and
| confirms the order by itself. Without a token and an account ID, checkout falls
| back to the shop's static QR + "I've paid" + staff check (config/shop.php).
|
| !! The token is a secret: put it in .env only, never in this file or in git.
| !! It expires after about 90 days: renew it on https://api-bakong.nbc.gov.kh
| !! The production API only answers requests from Cambodian IP addresses, so
| !! the server must be hosted in Cambodia. `php artisan bakong:check` tests all this.
*/

return [

    // Production: https://api-bakong.nbc.gov.kh   Test (SIT): https://sit-api-bakong.nbc.gov.kh
    'base_url' => rtrim((string) env('BAKONG_BASE_URL', 'https://api-bakong.nbc.gov.kh'), '/'),

    'token' => env('BAKONG_TOKEN'),

    // The account that receives the money, as in the shop's own KHQR (tag 29):
    // - a personal Bakong ID (name@aclb, name@abaa, name@wing...) alone, or
    // - a bank's shared ID plus the account number, e.g. ACLEDA: khqr@aclb + account + "ACLEDA"
    'account_id'     => env('BAKONG_ACCOUNT_ID'),
    'account_info'   => env('BAKONG_ACCOUNT_INFO'),
    'acquiring_bank' => env('BAKONG_ACQUIRING_BANK'),

    // Currencies the customer can choose on the payment page (first = shown first)
    'currencies' => array_values(array_intersect(
        array_map('trim', explode(',', strtoupper((string) env('BAKONG_CURRENCIES', 'USD,KHR')))),
        ['USD', 'KHR']
    )) ?: ['USD'],

    // Shown in the customer's bank app (KHQR limits: name 25, city 15 characters)
    'merchant_name' => env('BAKONG_MERCHANT_NAME', 'GAMMAX'),
    'merchant_city' => env('BAKONG_MERCHANT_CITY', 'Phnom Penh'),

    // How long one QR can be paid. A new one can be made until the order's deadline.
    'qr_minutes' => (int) env('BAKONG_QR_MINUTES', 15),

    // Bakong allows 100 requests per day per token. The shop counts its own requests
    // (any 24 hours) and stops automatic checks before the limit; the last `reserve`
    // requests are kept for `bakong:check` and the last look before an order is cancelled.
    'daily_limit' => (int) env('BAKONG_DAILY_LIMIT', 100),
    'reserve'     => (int) env('BAKONG_RESERVE', 10),

    // At most one automatic check every N seconds. One request checks every waiting QR at once.
    'check_every' => (int) env('BAKONG_CHECK_EVERY', 30),

    // Seconds to wait for Bakong before giving up (the next check tries again)
    'timeout' => (int) env('BAKONG_TIMEOUT', 10),
];
