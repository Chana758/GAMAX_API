<?php

/*
|--------------------------------------------------------------------------
| Shop rules for checkout and orders
|--------------------------------------------------------------------------
| The server always calculates order totals from these values. The storefront
| only displays them (GET /api/v1/settings), so a customer cannot change a price
| or a fee from the browser.
|
| !! The shipping and COD fees below are SAMPLE values copied from the old
| !! storefront. Replace them with the shop's real rates before going live.
| After editing on a server that caches config, run: php artisan config:clear
*/

return [

    'currency' => 'USD',

    // Orders whose item total reaches this amount ship free. 0 = never free.
    'free_shipping_over' => 50,

    // Delivery zones: delivery fee per order, extra fee for Cash on Delivery,
    // and the estimated delivery time shown to the customer (business days).
    'zones' => [
        'capital' => ['shipping_fee' => 2, 'cod_fee' => 0, 'delivery_days' => '1-3'],
        'near'    => ['shipping_fee' => 3, 'cod_fee' => 1, 'delivery_days' => '3-5'],
        'mid'     => ['shipping_fee' => 5, 'cod_fee' => 2, 'delivery_days' => '3-5'],
        'far'     => ['shipping_fee' => 7, 'cod_fee' => 3, 'delivery_days' => '3-5'],
    ],

    // Province => zone. These names are what customers choose and what is saved on orders.
    'provinces' => [
        'Phnom Penh'       => 'capital',
        'Kandal'           => 'near',
        'Kampong Speu'     => 'near',
        'Takeo'            => 'near',
        'Prey Veng'        => 'near',
        'Svay Rieng'       => 'near',
        'Kampong Cham'     => 'mid',
        'Tboung Khmum'     => 'mid',
        'Kampong Chhnang'  => 'mid',
        'Kampong Thom'     => 'mid',
        'Kampot'           => 'mid',
        'Kep'              => 'mid',
        'Preah Sihanouk'   => 'mid',
        'Siem Reap'        => 'mid',
        'Battambang'       => 'mid',
        'Pursat'           => 'mid',
        'Koh Kong'         => 'far',
        'Pailin'           => 'far',
        'Banteay Meanchey' => 'far',
        'Oddar Meanchey'   => 'far',
        'Preah Vihear'     => 'far',
        'Stung Treng'      => 'far',
        'Kratie'           => 'far',
        'Mondulkiri'       => 'far',
        'Ratanakiri'       => 'far',
    ],

    // Provinces where Cash on Delivery is not offered, e.g. ['Mondulkiri']
    'cod_excluded_provinces' => [],

    // Payment methods shown at checkout, in this order.
    // ('aba' card payments need an ABA PayWay merchant account first.)
    'payment_methods' => ['khqr', 'cod'],

    // true = orders paid by KHQR ship free (an incentive to pay online). Business decision.
    'free_shipping_for_prepaid' => false,

    /*
    | KHQR: after ordering, the customer scans the shop's QR (storefront file
    | src/assets/Images/QR.jpg), pays, and taps "I've paid". Staff check the bank
    | app and mark the order paid, which confirms it.
    | The current QR is SAM CHANNA's static ACLEDA QR in riel: it holds no amount,
    | so the customer types the riel amount shown on the payment screen.
    */
    'khqr' => [
        'account_name'     => 'SAM CHANNA',
        'bank'             => 'ACLEDA',
        'currency'         => 'KHR',
        'khr_per_usd'      => 4100,
        'pay_within_hours' => 24,
    ],

    // Highest order total accepted as Cash on Delivery (null = no limit)
    'cod_max_total' => null,

    // Most units of one product option in one order
    'max_quantity_per_item' => 10,

    // Saved delivery addresses per customer
    'max_addresses' => 10,

    /*
    | How customers reach the shop: shown on the Contact page and in the footer
    | (empty = not shown), and where Contact page messages are emailed.
    */
    'contact' => [
        'email'    => env('SHOP_CONTACT_EMAIL', env('MAIL_FROM_ADDRESS')),
        'phone'    => env('SHOP_CONTACT_PHONE'),
        'address'  => env('SHOP_CONTACT_ADDRESS'),
        'hours'    => env('SHOP_CONTACT_HOURS', '8:00 AM – 8:00 PM, every day'),
        'facebook' => env('SHOP_FACEBOOK_URL'),
        'telegram' => env('SHOP_TELEGRAM_URL'),
    ],

    /*
    | Login email of the admin account that db:seed creates. Order and
    | contact emails for the admin go here, so use a real inbox.
    */
    'admin_email' => env('ADMIN_EMAIL', 'admin@gammax.com'),
    'admin_password' => env('ADMIN_PASSWORD'),

    /*
    | Fallback staff recipients for order / contact alerts, used ONLY when no
    | active user has the admin or staff role. Comma-separated user IDs in .env,
    | e.g. SHOP_STAFF_IDS=5,6. Empty by default so customers can never receive
    | staff alerts by accident.
    */
    'staff_ids' => array_values(array_filter(array_map(
        'intval',
        explode(',', (string) env('SHOP_STAFF_IDS', ''))
    ))),

    /*
    | Portfolio demo (deploy/render): shared logins that anyone may use. The password is public
    | on purpose. Off on a real shop.
    */
    'demo' => [
        'enabled'        => (bool) env('SHOP_DEMO', false),
        'password'       => env('SHOP_DEMO_PASSWORD', 'Demo12345'),
        'staff_email'    => 'staff@gammax.demo',
        'customer_email' => 'customer@gammax.demo',
    ],

    // Days in reports and messages are counted in the shop's time
    'timezone' => env('SHOP_TIMEZONE', 'Asia/Phnom_Penh'),

    // Staff get a Telegram alert when an order leaves this many units or fewer of an option (0 = off)
    'low_stock_at' => (int) env('SHOP_LOW_STOCK_AT', 3),

    /*
    | Promises shown to customers (FAQs, About, Terms, checkout). SAMPLE wording:
    | the owner confirms them, then changes them in Admin > Settings.
    */
    'policy' => [
        'warranty'               => "Every product comes with the official manufacturer's warranty. The period depends on the brand and model (usually 1–2 years): ask us before you buy and we'll confirm it. Keep your order number as proof of purchase, and we help you with any warranty claim.",
        'warranty_short'         => "Every product has the official manufacturer's warranty, and we help you with claims.",
        'return_days'            => 7,
        'pc_setup'               => 'Yes. Every PC we build for you is set up before delivery: we install Windows and the drivers and test it, with no charge for the setup.',
        'inspect'                => 'You may inspect the item on delivery and refuse it if it is damaged or not as ordered.',
        'refund_if_shop_cancels' => '100% refund if we cancel the order, the item is out of stock, or we do not ship within 7 days.',
    ],
];