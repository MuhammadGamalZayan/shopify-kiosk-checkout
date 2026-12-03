<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Shopify App Proxy
    |--------------------------------------------------------------------------
    |
    | Every kiosk request reaches Laravel through the store's App Proxy, which
    | signs it with the app's client secret (config/services.php: shopify).
    | A request whose timestamp is further than this from the server clock
    | is refused, so a captured signed URL stops working quickly.
    |
    */

    'proxy' => [
        'max_clock_skew_seconds' => (int) env('KIOSK_PROXY_MAX_CLOCK_SKEW', 300),
    ],

    /*
    |--------------------------------------------------------------------------
    | Rate limits (requests per minute)
    |--------------------------------------------------------------------------
    |
    | "per_kiosk" covers polling the card machine (one request every 3 seconds).
    | "checkouts_per_kiosk" limits how many orders one kiosk can start.
    | "per_ip" runs before the signature check. Proxied requests come from
    | Shopify's servers, so it is generous and only slows down direct abuse.
    |
    */

    'rate_limits' => [
        'per_ip' => (int) env('KIOSK_RATE_LIMIT_PER_IP', 300),
        'per_kiosk' => (int) env('KIOSK_RATE_LIMIT_PER_KIOSK', 60),
        'checkouts_per_kiosk' => (int) env('KIOSK_RATE_LIMIT_CHECKOUTS', 10),
    ],

    /*
    |--------------------------------------------------------------------------
    | Orders
    |--------------------------------------------------------------------------
    |
    | currency: the only currency accepted from the kiosk page.
    | vat_rate: percent INCLUDED in prices, added to the Shopify order as a tax
    |   line (0 = no tax line, like the old PHP script). Confirm with accounting.
    | limits: guard rails on what one order may contain.
    |
    */

    'currency' => 'EGP',

    /*
    | The branches' local time: "today" on the kitchen board is this zone's day.
    */

    'timezone' => env('KIOSK_TIMEZONE', 'Africa/Cairo'),

    'vat_rate' => (float) env('KIOSK_VAT_RATE', 0),

    'limits' => [
        'lines' => 30,
        'quantity_per_line' => 50,
        'total_quantity' => 100,
    ],

    'order_tags' => ['kiosk'],

    /*
    | Discounts. Shopify prices the cart (coupons, automatic and app discounts) through
    | the Storefront API; country is the buyer country used for that cart.
    | failed_tries_per_minute: wrong or unusable coupon codes one kiosk may try per
    | minute before it has to wait (stops guessing codes).
    */

    'discounts' => [
        'country' => env('KIOSK_COUNTRY', 'EG'),
        'failed_tries_per_minute' => (int) env('KIOSK_COUPON_TRIES_PER_MINUTE', 10),
    ],

    /*
    | What the customer is told on the success page, the receipt and the SMS.
    */

    'instructions' => [
        'cash' => 'Please proceed to the cashier for payment.',
        'card' => 'Please go to the fridge to collect your order.',
    ],

    /*
    | Card machine. payment_window_seconds: how long the customer has to pay on the
    | machine (the old page waited 90 seconds). check_every_seconds: Paymob is asked at
    | most this often per checkout, however often the page polls. late_check_minutes:
    | after the window, the cron keeps asking Paymob this long, so a payment that
    | arrives late still becomes an order instead of being lost.
    */

    'card' => [
        'payment_window_seconds' => (int) env('KIOSK_CARD_WINDOW_SECONDS', 90),
        'check_every_seconds' => 2,
        'late_check_minutes' => 15,
    ],

    /*
    | Background retries (cron: schedule:run every minute).
    */

    'retries' => [
        'order_max_attempts' => 10,
        'sms_max_attempts' => 5,
        'sms_max_age_minutes' => 30,
    ],

];
