<?php

use App\Enums\CheckoutStatus;
use App\Jobs\SendCheckoutSms;
use App\Models\Kiosk;
use App\Models\KioskCheckout;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

const QUOTE = '/api/kiosk/v1/checkouts/quote';
const PLACE = '/api/kiosk/v1/checkouts';

beforeEach(function () {
    useTestShop();
    config([
        'services.shopify.storefront_private_token' => 'shpss_private',
        'services.sms.url' => 'https://sms.test/SMSSender.asmx',
        'services.sms.sender' => 'Kiosk',
    ]);
    $this->freezeTime();
    $this->kiosk = Kiosk::factory()->create(['branch' => 'Downtown', 'shopify_customer_id' => 7001]);

    $this->variants = [
        111 => ['product' => 'Chocolate cake', 'price' => '120.00'],
        222 => ['product' => 'Gelato cup', 'price' => '150.00'],
        333 => ['product' => 'Tea', 'price' => '40.00'],
    ];

    // What Shopify's cart says: discounts per line (by our line index), codes, warnings.
    $this->allocations = [];
    $this->codes = [];
    $this->warnings = [];
    $this->couponLimits = null;
    $this->storefrontDown = false;
    // Whether the app may make its own Storefront token (unauthenticated_* scopes).
    $this->appTokenAllowed = false;
    $this->appTokensMade = 0;
    $this->ordersMade = 0;

    Http::fake(function (Request $request) {
        if (str_contains($request->url(), '/admin/oauth/access_token')) {
            return Http::response(['access_token' => 'shpat_test', 'expires_in' => 86399]);
        }

        $body = json_decode($request->body(), true);
        $query = $body['query'] ?? '';

        if (str_contains($request->url(), '/api/2026-10/graphql.json') && ! str_contains($request->url(), '/admin/')) {
            if ($this->storefrontDown) {
                return Http::response('down', 503);
            }

            $lines = collect($body['variables']['input']['lines'])->map(fn (array $line) => [
                'quantity' => $line['quantity'],
                'attribute' => ['value' => collect($line['attributes'])->firstWhere('key', '_kiosk_line')['value']],
                'discountAllocations' => $this->allocations[(int) collect($line['attributes'])->firstWhere('key', '_kiosk_line')['value']] ?? [],
            ]);

            return Http::response(['data' => ['cartCreate' => [
                'cart' => [
                    'discountCodes' => $this->codes,
                    'cost' => ['totalAmount' => ['amount' => '0.0', 'currencyCode' => 'EGP']],
                    'lines' => ['nodes' => $lines->all()],
                ],
                'userErrors' => [],
                'warnings' => $this->warnings,
            ]]]);
        }

        if (str_contains($query, 'KioskVariants')) {
            return Http::response(['data' => ['nodes' => collect($body['variables']['ids'])->map(function (string $gid) {
                $id = (int) Str::afterLast($gid, '/');
                $variant = $this->variants[$id];

                return [
                    'id' => $gid, 'legacyResourceId' => (string) $id, 'title' => 'Default Title', 'price' => $variant['price'],
                    'availableForSale' => true, 'inventoryPolicy' => 'DENY', 'inventoryQuantity' => 50,
                    'inventoryItem' => ['tracked' => true], 'product' => ['title' => $variant['product'], 'status' => 'ACTIVE'],
                ];
            })->all()]]);
        }

        if (str_contains($query, 'KioskStorefrontTokens')) {
            return $this->appTokenAllowed
                ? Http::response(['data' => ['shop' => ['storefrontAccessTokens' => ['nodes' => [['title' => 'Other app', 'accessToken' => 'not-ours']]]]]])
                : Http::response(['errors' => [['message' => 'Access denied', 'extensions' => ['code' => 'ACCESS_DENIED']]]]);
        }

        if (str_contains($query, 'KioskStorefrontTokenCreate')) {
            $this->appTokensMade++;

            return Http::response(['data' => ['storefrontAccessTokenCreate' => [
                'storefrontAccessToken' => ['accessToken' => 'app-storefront-token'],
                'userErrors' => [],
            ]]]);
        }

        if (str_contains($query, 'KioskCouponLimits')) {
            return Http::response(['data' => ['codeDiscountNodeByCode' => $this->couponLimits === null ? null : ['codeDiscount' => $this->couponLimits]]]);
        }

        if (str_contains($query, 'KioskOrderCreate')) {
            return Http::response(['data' => ['orderCreate' => [
                'order' => ['id' => 'gid://shopify/Order/'.(9000 + ++$this->ordersMade), 'name' => '#'.(1051 + $this->ordersMade), 'createdAt' => '2026-12-04T12:00:00Z', 'currentTotalTaxSet' => ['shopMoney' => ['amount' => '0.0']]],
                'userErrors' => [],
            ]]]);
        }

        if (str_contains($request->url(), 'sms.test')) {
            return Http::response('<SendSMSResult>OK</SendSMSResult>');
        }

        return Http::response('unexpected', 500);
    });
});

/**
 * 1 cake (120) + 2 gelato (300) + 1 tea (40) = 460 EGP.
 *
 * @return list<array<string, mixed>>
 */
function discountCart(): array
{
    return [
        ['variant_id' => 111, 'quantity' => 1, 'properties' => [], 'note' => null],
        ['variant_id' => 222, 'quantity' => 2, 'properties' => [], 'note' => null],
        ['variant_id' => 333, 'quantity' => 1, 'properties' => ['_gift' => 'kite'], 'note' => null],
    ];
}

/** Free tea (automatic) and SAVE10 = 10% of the other 420 EGP. */
function freeTeaAndSave10(): void
{
    test()->allocations = [
        0 => [['discountedAmount' => ['amount' => '12.0'], 'code' => 'save10']],
        1 => [['discountedAmount' => ['amount' => '30.0'], 'code' => 'save10']],
        2 => [['discountedAmount' => ['amount' => '40.0'], 'title' => 'Free tea with any cake']],
    ];
    test()->codes = [['code' => 'SAVE10', 'applicable' => true]];
}

function quote(array $payload, ?Kiosk $kiosk = null): TestResponse
{
    return test()->postJson(kioskProxyUrl($kiosk ?? test()->kiosk, QUOTE), $payload);
}

function placeWithCoupon(array $overrides = []): TestResponse
{
    return test()->postJson(kioskProxyUrl(test()->kiosk, PLACE), array_replace([
        'idempotency_key' => (string) Str::uuid(),
        'payment_method' => 'cash',
        'customer' => ['name' => 'Sara Adel', 'phone' => '01000000001'],
        'lines' => discountCart(),
        'expected_total' => 37800,
        'currency' => 'EGP',
        'discount_code' => 'SAVE10',
    ], $overrides));
}

function storefrontRequests(): Collection
{
    return collect(Http::recorded())
        ->map(fn (array $pair) => $pair[0])
        ->filter(fn (Request $request) => str_contains($request->url(), '/api/2026-10/graphql.json') && ! str_contains($request->url(), '/admin/'))
        ->values();
}

it('asks Shopify\'s own cart for the discounts and shows them per line', function () {
    freeTeaAndSave10();

    quote(['lines' => discountCart(), 'discount_code' => ' save10 '])
        ->assertOk()
        ->assertJsonPath('data.subtotal.amount', 46000)
        ->assertJsonPath('data.discount_total.amount', 8200)
        ->assertJsonPath('data.total', ['amount' => 37800, 'formatted' => '378 EGP'])
        ->assertJsonPath('data.coupon', ['code' => 'SAVE10', 'applied' => true, 'message' => null])
        ->assertJsonPath('data.discounts.0.label', 'Free tea with any cake')
        ->assertJsonPath('data.discounts.0.amount.amount', 4000)
        ->assertJsonPath('data.discounts.1', ['label' => 'Coupon SAVE10', 'code' => 'SAVE10', 'amount' => ['amount' => 4200, 'formatted' => '42 EGP']])
        ->assertJsonPath('data.lines.2.final_total', ['amount' => 0, 'formatted' => '0 EGP'])
        ->assertJsonPath('data.lines.1.final_total.amount', 27000);

    $request = storefrontRequests()->sole();
    $input = json_decode($request->body(), true)['variables']['input'];

    expect($request->header('Shopify-Storefront-Private-Token'))->toBe(['shpss_private'])
        ->and($request->url())->toBe('https://'.TEST_SHOP.'/api/2026-10/graphql.json')
        ->and($input['discountCodes'])->toBe(['SAVE10'])
        ->and($input['buyerIdentity'])->toBe(['countryCode' => 'EG'])
        ->and($input['lines'][2])->toBe([
            'merchandiseId' => 'gid://shopify/ProductVariant/333',
            'quantity' => 1,
            'attributes' => [['key' => '_kiosk_line', 'value' => '2'], ['key' => '_gift', 'value' => 'kite']],
        ]);
});

it('reads a coupon scanned from a QR link', function () {
    freeTeaAndSave10();

    quote(['lines' => discountCart(), 'discount_code' => 'https://shop.test/discount/save10?redirect=%2F'])
        ->assertOk()
        ->assertJsonPath('data.coupon.code', 'SAVE10');
});

it('answers a coupon Shopify won\'t take with the reason, not an error', function () {
    $this->codes = [['code' => 'OLD5', 'applicable' => false]];
    $this->warnings = [['code' => 'DISCOUNT_CURRENTLY_INACTIVE', 'message' => 'inactive', 'target' => 'gid://shopify/Cart/1']];

    quote(['lines' => discountCart(), 'discount_code' => 'old5'])
        ->assertOk()
        ->assertJsonPath('data.coupon', ['code' => 'OLD5', 'applied' => false, 'message' => 'Coupon OLD5 isn’t active right now.'])
        ->assertJsonPath('data.total.amount', 46000);
});

it('makes a kiosk wait after too many wrong coupons', function () {
    $this->codes = [['code' => 'GUESS', 'applicable' => false]];
    $this->warnings = [['code' => 'DISCOUNT_NOT_FOUND', 'message' => 'not found', 'target' => 'gid://shopify/Cart/1']];

    foreach (range(1, 10) as $try) {
        quote(['lines' => discountCart(), 'discount_code' => 'GUESS'])->assertOk();
    }

    quote(['lines' => discountCart(), 'discount_code' => 'GUESS'])
        ->assertStatus(429)
        ->assertJsonPath('code', 'too_many_coupon_tries');

    // Without a coupon the page still gets its prices.
    quote(['lines' => discountCart()])->assertOk();
});

it('places the order with Shopify\'s discounts as one amount under the coupon', function () {
    Bus::fake([SendCheckoutSms::class]);
    freeTeaAndSave10();

    placeWithCoupon()
        ->assertCreated()
        ->assertJsonPath('data.total.amount', 37800)
        ->assertJsonPath('data.order.subtotal.amount', 46000)
        ->assertJsonPath('data.order.discount_code', 'SAVE10')
        ->assertJsonPath('data.order.discounts.1.label', 'Coupon SAVE10')
        ->assertJsonPath('data.order.lines.2.options', [])
        ->assertJsonPath('data.order.lines.2.final_total.amount', 0);

    $checkout = KioskCheckout::sole();
    expect($checkout->total)->toBe(37800)
        ->and($checkout->subtotal)->toBe(46000)
        ->and($checkout->discount_total)->toBe(8200)
        ->and($checkout->discount_code)->toBe('SAVE10')
        ->and($checkout->lines[2]['discount'])->toBe(4000);

    $order = collect(Http::recorded())->map(fn ($pair) => json_decode($pair[0]->body(), true))
        ->first(fn ($body) => str_contains($body['query'] ?? '', 'KioskOrderCreate'))['variables']['order'];

    expect($order['discountCode'])->toBe(['itemFixedDiscountCode' => [
        'code' => 'SAVE10',
        'amountSet' => ['shopMoney' => ['amount' => '82.00', 'currencyCode' => 'EGP']],
    ]])
        ->and($order['lineItems'][2]['priceSet']['shopMoney']['amount'])->toBe('40.00')
        ->and($order['note'])->toContain('Discounts: Free tea with any cake −40 EGP; Coupon SAVE10 −42 EGP')
        ->and($order['customAttributes'])->toContain(['key' => 'Coupon', 'value' => 'SAVE10'])
        ->and(SendCheckoutSms::message($checkout->refresh()))->toContain('Total: 378 EGP (you saved 82 EGP)');
});

it('refuses the order when the coupon stopped applying, and stores nothing', function () {
    $this->codes = [['code' => 'SAVE10', 'applicable' => false]];
    $this->warnings = [['code' => 'DISCOUNT_USAGE_LIMIT_REACHED', 'message' => 'used', 'target' => 'gid://shopify/Cart/1']];

    placeWithCoupon()
        ->assertStatus(409)
        ->assertJsonPath('code', 'coupon_not_applicable')
        ->assertJsonPath('message', 'Coupon SAVE10 has already been used.');

    expect(KioskCheckout::count())->toBe(0);
});

it('refuses a total that is not Shopify\'s discounted total', function () {
    freeTeaAndSave10();

    placeWithCoupon(['expected_total' => 46000])
        ->assertStatus(409)
        ->assertJsonPath('code', 'price_changed');
});

it('stops a one-time coupon from being used twice before Shopify counts it', function () {
    Bus::fake([SendCheckoutSms::class]);
    freeTeaAndSave10();
    $this->couponLimits = ['usageLimit' => 1, 'appliesOncePerCustomer' => false, 'asyncUsageCount' => 0];

    placeWithCoupon()->assertCreated();

    placeWithCoupon(['customer' => ['name' => 'Omar Ali', 'phone' => '01100000002']])
        ->assertStatus(409)
        ->assertJsonPath('code', 'coupon_used_up');
});

it('keeps "one use per customer" by mobile number', function () {
    Bus::fake([SendCheckoutSms::class]);
    freeTeaAndSave10();
    $this->couponLimits = ['usageLimit' => null, 'appliesOncePerCustomer' => true, 'asyncUsageCount' => 3];

    placeWithCoupon()->assertCreated();

    placeWithCoupon()
        ->assertStatus(409)
        ->assertJsonPath('code', 'coupon_already_used');

    placeWithCoupon(['customer' => ['name' => 'Omar Ali', 'phone' => '01100000002']])->assertCreated();
});

it('does not count failed orders as coupon uses', function () {
    Bus::fake([SendCheckoutSms::class]);
    freeTeaAndSave10();
    $this->couponLimits = ['usageLimit' => 1, 'appliesOncePerCustomer' => false, 'asyncUsageCount' => 0];

    (new KioskCheckout)->forceFill([
        'kiosk_id' => $this->kiosk->id,
        'idempotency_key' => (string) Str::uuid(),
        'payment_method' => 'card',
        'status' => CheckoutStatus::Expired,
        'customer_name' => 'Omar Ali',
        'customer_phone' => '01100000002',
        'lines' => [],
        'total' => 37800,
        'currency' => 'EGP',
        'discount_code' => 'SAVE10',
        'sms_status' => 'skipped',
    ])->save();

    placeWithCoupon()->assertCreated();
});

it('prices without discounts while there is no Storefront token, and refuses coupons', function () {
    config(['services.shopify.storefront_private_token' => null]);

    quote(['lines' => discountCart()])
        ->assertOk()
        ->assertJsonPath('data.total.amount', 46000)
        ->assertJsonPath('data.discounts', []);

    quote(['lines' => discountCart(), 'discount_code' => 'SAVE10'])
        ->assertStatus(409)
        ->assertJsonPath('code', 'coupons_unavailable');

    expect(storefrontRequests())->toBeEmpty();
});

it('tells the kiosk to retry when Shopify can\'t price the cart', function () {
    $this->storefrontDown = true;

    quote(['lines' => discountCart()])
        ->assertStatus(409)
        ->assertJsonPath('code', 'pricing_unavailable');
});

it('makes its own Storefront token when none is in .env, once', function () {
    config(['services.shopify.storefront_private_token' => null]);
    $this->appTokenAllowed = true;
    freeTeaAndSave10();

    quote(['lines' => discountCart(), 'discount_code' => 'SAVE10'])
        ->assertOk()
        ->assertJsonPath('data.coupon.applied', true)
        ->assertJsonPath('data.total.amount', 37800);
    quote(['lines' => discountCart(), 'discount_code' => 'SAVE10'])->assertOk();

    expect($this->appTokensMade)->toBe(1);
    $request = storefrontRequests()->last();
    expect($request->header('X-Shopify-Storefront-Access-Token'))->toBe(['app-storefront-token'])
        ->and($request->hasHeader('Shopify-Storefront-Private-Token'))->toBeFalse();
});
