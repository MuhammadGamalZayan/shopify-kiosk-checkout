<?php

use App\Models\Kiosk;
use App\Services\Shopify\AppProxySignature;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| Feature tests run on Laravel's TestCase. Tests that touch the database add
| `uses(RefreshDatabase::class)` themselves.
|
*/

pest()->extend(TestCase::class)->in('Feature');

const TEST_SHOP = 'demo-kiosk.myshopify.com';
const TEST_SECRET = 'test-client-secret';

/**
 * Points the app at the fake shop and secret used by the signed test requests.
 */
function useTestShop(): void
{
    config([
        'services.shopify.shop_domain' => TEST_SHOP,
        'services.shopify.client_id' => 'test-client-id',
        'services.shopify.client_secret' => TEST_SECRET,
        'services.shopify.admin_access_token' => null,
    ]);
}

/**
 * The URL Shopify's App Proxy would call for $kiosk, signed with $secret.
 *
 * @param  array<string, string>  $overrides
 */
function kioskProxyUrl(Kiosk $kiosk, string $path = '/api/kiosk/v1/session', array $overrides = [], string $secret = TEST_SECRET): string
{
    $parameters = array_merge([
        'shop' => TEST_SHOP,
        'logged_in_customer_id' => (string) $kiosk->shopify_customer_id,
        'path_prefix' => '/apps/kiosk',
        'timestamp' => (string) now()->getTimestamp(),
    ], $overrides);

    $parameters['signature'] = (new AppProxySignature($secret))->sign($parameters);

    return $path.'?'.http_build_query($parameters);
}
