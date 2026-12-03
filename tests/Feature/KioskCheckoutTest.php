<?php

use App\Enums\CheckoutStatus;
use App\Enums\SmsStatus;
use App\Models\Kiosk;
use App\Models\KioskCheckout;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

const CHECKOUTS = '/api/kiosk/v1/checkouts';
const SMS_URL = 'https://sms.test/SMSSender.asmx';

beforeEach(function () {
    useTestShop();
    config([
        'services.sms.url' => SMS_URL,
        'services.sms.username' => 'kiosk',
        'services.sms.password' => 'sms-password',
        'services.sms.sender' => 'Kiosk',
    ]);
    // No coupons in these tests: the app has no Storefront token (see KioskDiscountsTest).
    Cache::put('shopify:storefront-app-token', 'none');
    $this->freezeTime();
    $this->kiosk = Kiosk::factory()->create(['name' => 'Kiosk 1', 'branch' => 'Downtown', 'shopify_customer_id' => 7001]);

    // Shopify's view of the catalogue: variant id => [title, price, stock, ...]
    $this->variants = [
        111 => ['product' => 'Parfaite Waffle', 'title' => 'Default Title', 'price' => '100.00', 'stock' => 20],
        222 => ['product' => 'Gelato cup', 'title' => 'Medium / Pistachio', 'price' => '150.00', 'stock' => 20],
    ];
    $this->orderCreateResponse = fn () => Http::response(['data' => ['orderCreate' => [
        'order' => [
            'id' => 'gid://shopify/Order/9001',
            'name' => '#1045',
            'createdAt' => '2026-12-01T12:32:10Z',
            'currentTotalTaxSet' => ['shopMoney' => ['amount' => '0.0']],
        ],
        'userErrors' => [],
    ]]]);

    $this->smsResponse = fn () => Http::response('<soap:Envelope><SendSMSResult>OK</SendSMSResult></soap:Envelope>');

    // Paymob: what transaction_inquiry answers (no transaction yet by default).
    config(['services.paymob.base_url' => 'https://paymob.test', 'services.paymob.api_key' => 'paymob-key']);
    $this->paymobInquiry = fn () => Http::response(['detail' => 'No transaction yet'], 404);
    $this->paymobOrderResponse = fn () => Http::response(['id' => 555001]);

    Http::fake(function (Request $request) {
        if (str_starts_with($request->url(), 'https://paymob.test')) {
            return match (parse_url($request->url(), PHP_URL_PATH)) {
                '/api/auth/tokens' => Http::response(['token' => 'paymob-token']),
                '/api/ecommerce/orders' => ($this->paymobOrderResponse)(),
                '/api/ecommerce/orders/transaction_inquiry' => ($this->paymobInquiry)(),
                default => Http::response('unexpected', 500),
            };
        }

        if (str_contains($request->url(), '/admin/oauth/access_token')) {
            return Http::response(['access_token' => 'shpat_test', 'scope' => 'write_orders', 'expires_in' => 86399]);
        }

        if (str_contains($request->url(), '/graphql.json')) {
            $body = json_decode($request->body(), true);
            $query = $body['query'];

            if (str_contains($query, 'KioskVariants')) {
                return Http::response(['data' => ['nodes' => collect($body['variables']['ids'])
                    ->map(function (string $gid) {
                        $id = (int) Str::afterLast($gid, '/');
                        $variant = $this->variants[$id] ?? null;

                        return $variant === null ? null : [
                            'id' => $gid,
                            'legacyResourceId' => (string) $id,
                            'title' => $variant['title'],
                            'price' => $variant['price'],
                            'availableForSale' => $variant['stock'] > 0,
                            'inventoryPolicy' => 'DENY',
                            'inventoryQuantity' => $variant['stock'],
                            'inventoryItem' => ['tracked' => true],
                            'product' => ['title' => $variant['product'], 'status' => 'ACTIVE'],
                        ];
                    })->all()]]);
            }

            if (str_contains($query, 'KioskOrderCreate')) {
                return ($this->orderCreateResponse)();
            }

            if (str_contains($query, 'KioskOrderBySource')) {
                return Http::response(['data' => ['orders' => ['nodes' => []]]]);
            }
        }

        if ($request->url() === SMS_URL) {
            return ($this->smsResponse)();
        }

        return Http::response('unexpected request', 500);
    });
});

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function cashOrder(array $overrides = []): array
{
    return array_replace_recursive([
        'idempotency_key' => (string) Str::uuid(),
        'payment_method' => 'cash',
        'customer' => ['name' => 'Ahmed Ali', 'phone' => '01012345678'],
        'lines' => [
            ['variant_id' => 111, 'quantity' => 1, 'properties' => [], 'note' => null],
            ['variant_id' => 222, 'quantity' => 2, 'properties' => [], 'note' => 'no sauce'],
        ],
        'expected_total' => 40000,
        'currency' => 'EGP',
    ], $overrides);
}

function placeOrder(array $payload, ?Kiosk $kiosk = null): TestResponse
{
    return test()->postJson(kioskProxyUrl($kiosk ?? test()->kiosk, CHECKOUTS), $payload);
}

function sentGraphql(string $operation): Collection
{
    return collect(Http::recorded())
        ->map(fn (array $pair) => $pair[0])
        ->filter(fn (Request $request) => str_contains($request->url(), 'graphql.json') && str_contains($request->body(), $operation))
        ->map(fn (Request $request) => json_decode($request->body(), true))
        ->values();
}

it('places a cash order on Shopify with prices taken from Shopify', function () {
    $response = placeOrder(cashOrder())
        ->assertCreated()
        ->assertJsonPath('data.status', 'completed')
        ->assertJsonPath('data.payment_method', 'cash')
        ->assertJsonPath('data.total', ['amount' => 40000, 'formatted' => '400 EGP'])
        ->assertJsonPath('data.error', null)
        ->assertJsonPath('data.order.name', '#1045')
        ->assertJsonPath('data.order.payment_status', 'pending')
        ->assertJsonPath('data.order.phone_masked', '010•••••678')
        ->assertJsonPath('data.order.instruction', 'Please proceed to the cashier for payment.')
        ->assertJsonPath('data.order.lines.1.line_total.formatted', '300 EGP');

    $checkout = KioskCheckout::sole();
    expect($checkout->status)->toBe(CheckoutStatus::Completed)
        ->and($checkout->shopify_order_id)->toBe('gid://shopify/Order/9001')
        ->and($response->json('data.id'))->toBe($checkout->uuid);

    $order = sentGraphql('KioskOrderCreate')->sole()['variables']['order'];
    expect($order['financialStatus'])->toBe('PENDING')
        ->and($order['sourceIdentifier'])->toBe($checkout->uuid)
        ->and($order['customer'])->toBe(['toAssociate' => ['id' => 'gid://shopify/Customer/7001']])
        ->and($order['tags'])->toBe(['kiosk', 'Cash', 'Downtown'])
        ->and($order)->not->toHaveKey('transactions')
        ->and($order['lineItems'][1])->toBe([
            'variantId' => 'gid://shopify/ProductVariant/222',
            'quantity' => 2,
            'priceSet' => ['shopMoney' => ['amount' => '150.00', 'currencyCode' => 'EGP']],
            'properties' => [['name' => 'Note', 'value' => 'no sauce']],
        ]);
});

it('sends the order SMS after answering, with the number as the old script sent it', function () {
    placeOrder(cashOrder())->assertCreated();

    Http::assertSent(fn (Request $request) => $request->url() === SMS_URL
        && str_contains($request->body(), '<SMSReceiver>1012345678</SMSReceiver>')
        && str_contains($request->body(), 'Your order #1045')
        && str_contains($request->body(), 'Total: 400 EGP')
        && str_contains($request->body(), 'Gelato cup (Medium / Pistachio) x2'));

    expect(KioskCheckout::sole()->sms_status)->toBe(SmsStatus::Sent);
});

it('never trusts the total from the browser', function () {
    placeOrder(cashOrder(['expected_total' => 100]))
        ->assertConflict()
        ->assertJsonPath('code', 'price_changed');

    expect(KioskCheckout::count())->toBe(0);
    expect(sentGraphql('KioskOrderCreate'))->toBeEmpty();
});

it('refuses items that sold out or are short on stock', function () {
    $this->variants[222]['stock'] = 1;

    placeOrder(cashOrder())
        ->assertConflict()
        ->assertJsonPath('code', 'out_of_stock')
        ->assertJsonPath('lines.0', ['variant_id' => 222, 'message' => 'Only 1 left of Gelato cup.']);

    expect(KioskCheckout::count())->toBe(0);
});

it('refuses an item that no longer exists', function () {
    placeOrder(cashOrder(['lines' => [['variant_id' => 999, 'quantity' => 1]], 'expected_total' => 0]))
        ->assertConflict()
        ->assertJsonPath('code', 'variant_unavailable');
});

it('returns the same checkout when the same request is sent twice', function () {
    $payload = cashOrder();

    $first = placeOrder($payload)->assertCreated();
    $second = placeOrder($payload)->assertOk();

    expect($second->json('data.id'))->toBe($first->json('data.id'))
        ->and(KioskCheckout::count())->toBe(1)
        ->and(sentGraphql('KioskOrderCreate'))->toHaveCount(1);
});

it('tells the customer when Shopify can\'t take a cash order, without charging anything', function () {
    $this->orderCreateResponse = fn () => Http::response('Service unavailable', 503);

    placeOrder(cashOrder())
        ->assertCreated()
        ->assertJsonPath('data.status', 'failed')
        ->assertJsonPath('data.error.code', 'order_failed')
        ->assertJsonPath('data.order', null);

    expect(KioskCheckout::sole()->sms_status)->toBe(SmsStatus::Skipped);
    Http::assertNotSent(fn (Request $request) => $request->url() === SMS_URL);
});

it('validates the customer details', function (array $customer, string $field) {
    placeOrder(cashOrder(['customer' => $customer]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors([$field]);
})->with([
    'missing name' => [['name' => ' '], 'customer.name'],
    'short phone' => [['phone' => '0101234'], 'customer.phone'],
    'not 01' => [['phone' => '02012345678'], 'customer.phone'],
    'unknown operator' => [['phone' => '01312345678'], 'customer.phone'],
]);

it('accepts a phone number typed in Arabic digits', function () {
    placeOrder(cashOrder(['customer' => ['phone' => '٠١٠١٢٣٤٥٦٧٨']]))->assertCreated();

    expect(KioskCheckout::sole()->customer_phone)->toBe('01012345678');
});

it('rejects fields the page is not allowed to send, such as prices', function () {
    $payload = cashOrder();
    $payload['lines'][0]['price'] = 1;

    placeOrder($payload)->assertUnprocessable()->assertJsonValidationErrors(['lines.0']);
});

/*
| Card machine (Paymob POS)
*/

function paidInquiry(int $amount = 40000): Closure
{
    return fn () => Http::response([
        'id' => 9988776,
        'success' => true,
        'pending' => false,
        'amount_cents' => $amount,
        'currency' => 'EGP',
        'order' => ['id' => 555001, 'payment_status' => 'PAID'],
    ]);
}

function pollCheckout(string $uuid): TestResponse
{
    test()->travel(3)->seconds();

    return test()->getJson(kioskProxyUrl(test()->kiosk, CHECKOUTS."/{$uuid}"));
}

it('sends the amount to this kiosk\'s card machine', function () {
    $this->kiosk->update(['paymob_terminal_id' => '100200']);

    $response = placeOrder(cashOrder(['payment_method' => 'card']))
        ->assertCreated()
        ->assertJsonPath('data.status', 'awaiting_payment')
        ->assertJsonPath('data.expires_at', now()->addSeconds(90)->toIso8601ZuluString())
        ->assertJsonPath('data.order', null);

    Http::assertSent(fn (Request $request) => $request->url() === 'https://paymob.test/api/ecommerce/orders'
        && $request['amount_cents'] === '40000'
        && $request['currency'] === 'EGP'
        && $request['send_pay_notification_to_terminal_id'] === 100200
        && $request['merchant_order_id'] === $response->json('data.id'));

    expect(sentGraphql('KioskOrderCreate'))->toBeEmpty();
});

it('creates a PAID Shopify order once the machine reports the payment', function () {
    $uuid = placeOrder(cashOrder(['payment_method' => 'card']))->json('data.id');

    pollCheckout($uuid)->assertJsonPath('data.status', 'awaiting_payment');

    $this->paymobInquiry = paidInquiry();
    pollCheckout($uuid)
        ->assertOk()
        ->assertJsonPath('data.status', 'completed')
        ->assertJsonPath('data.order.payment_status', 'paid')
        ->assertJsonPath('data.order.instruction', 'Please go to the fridge to collect your order.');

    $order = sentGraphql('KioskOrderCreate')->sole()['variables']['order'];
    expect($order['financialStatus'])->toBe('PAID')
        ->and($order['tags'])->toContain('Card')
        ->and($order['transactions'][0])->toMatchArray([
            'kind' => 'SALE',
            'status' => 'SUCCESS',
            'amountSet' => ['shopMoney' => ['amount' => '400.00', 'currencyCode' => 'EGP']],
            'authorizationCode' => '9988776',
        ]);

    Http::assertSent(fn (Request $request) => $request->url() === SMS_URL && str_contains($request->body(), 'Payment Method: Card'));
});

it('shows the bank\'s reason when the card is declined', function () {
    $uuid = placeOrder(cashOrder(['payment_method' => 'card']))->json('data.id');

    $this->paymobInquiry = fn () => Http::response([
        'id' => 9988777,
        'success' => false,
        'txn_response_code' => '51',
        'order' => ['payment_status' => 'UNPAID'],
    ]);

    pollCheckout($uuid)
        ->assertJsonPath('data.status', 'failed')
        ->assertJsonPath('data.error', ['code' => 'card_declined', 'message' => 'Insufficient funds. (Code 51)']);

    expect(sentGraphql('KioskOrderCreate'))->toBeEmpty();
});

it('expires when nobody pays within 90 seconds', function () {
    $uuid = placeOrder(cashOrder(['payment_method' => 'card']))->json('data.id');

    $this->travel(91)->seconds();
    pollCheckout($uuid)
        ->assertJsonPath('data.status', 'expired')
        ->assertJsonPath('data.error.code', 'payment_timeout');
});

it('still creates the order when the payment arrives after the page gave up', function () {
    $uuid = placeOrder(cashOrder(['payment_method' => 'card']))->json('data.id');
    $this->travel(91)->seconds();
    pollCheckout($uuid)->assertJsonPath('data.status', 'expired');

    $this->paymobInquiry = paidInquiry();
    $this->travel(1)->minutes();
    $this->artisan('kiosk:retry')->assertSuccessful();

    $checkout = KioskCheckout::sole();
    expect($checkout->status)->toBe(CheckoutStatus::Completed)
        ->and($checkout->shopify_order_name)->toBe('#1045');
});

it('keeps a paid checkout and retries the order when Shopify is down', function () {
    $uuid = placeOrder(cashOrder(['payment_method' => 'card']))->json('data.id');
    $this->paymobInquiry = paidInquiry();
    $this->orderCreateResponse = fn () => Http::response('down', 503);

    pollCheckout($uuid)->assertJsonPath('data.status', 'paid');

    $this->orderCreateResponse = fn () => Http::response(['data' => ['orderCreate' => [
        'order' => ['id' => 'gid://shopify/Order/9002', 'name' => '#1046', 'createdAt' => '2026-12-01T12:40:00Z', 'currentTotalTaxSet' => ['shopMoney' => ['amount' => '0.0']]],
        'userErrors' => [],
    ]]]);
    $this->travel(2)->minutes();
    $this->artisan('kiosk:retry')->assertSuccessful();

    expect(KioskCheckout::sole()->shopify_order_name)->toBe('#1046')
        ->and(sentGraphql('KioskOrderBySource'))->toHaveCount(1); // looked for an earlier order first
});

it('does not trust a paid amount that differs from the order', function () {
    $uuid = placeOrder(cashOrder(['payment_method' => 'card']))->json('data.id');
    $this->paymobInquiry = paidInquiry(amount: 100);

    pollCheckout($uuid)
        ->assertJsonPath('data.status', 'failed')
        ->assertJsonPath('data.error.code', 'amount_mismatch');

    expect(sentGraphql('KioskOrderCreate'))->toBeEmpty();
});

it('tells the customer when the card machine can\'t be reached, without charging', function () {
    $this->paymobOrderResponse = fn () => Http::response('down', 502);

    placeOrder(cashOrder(['payment_method' => 'card']))
        ->assertCreated()
        ->assertJsonPath('data.status', 'failed')
        ->assertJsonPath('data.error.code', 'machine_unavailable');
});

it('refuses card payments on a kiosk without a card machine', function () {
    $this->kiosk->update(['paymob_terminal_id' => null]);

    placeOrder(cashOrder(['payment_method' => 'card']))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['payment_method']);
});

it('asks Paymob at most once every few seconds however often the page polls', function () {
    $uuid = placeOrder(cashOrder(['payment_method' => 'card']))->json('data.id');
    $url = kioskProxyUrl($this->kiosk, CHECKOUTS."/{$uuid}");

    $this->travel(3)->seconds();
    $this->getJson($url)->assertOk();
    $this->getJson($url)->assertOk();
    $this->getJson($url)->assertOk();

    $inquiries = collect(Http::recorded())->filter(fn (array $pair) => str_ends_with($pair[0]->url(), 'transaction_inquiry'));
    expect($inquiries)->toHaveCount(1);
});

it('lets a kiosk read only its own checkouts', function () {
    $uuid = placeOrder(cashOrder())->json('data.id');
    $otherKiosk = Kiosk::factory()->create();

    $this->getJson(kioskProxyUrl($this->kiosk, CHECKOUTS."/{$uuid}"))
        ->assertOk()
        ->assertJsonPath('data.order.name', '#1045');

    $this->getJson(kioskProxyUrl($otherKiosk, CHECKOUTS."/{$uuid}"))->assertNotFound();
});

it('refuses an order that did not come through the signed App Proxy', function () {
    $this->postJson(CHECKOUTS.'?shop='.TEST_SHOP.'&logged_in_customer_id=7001', cashOrder())->assertUnauthorized();

    expect(KioskCheckout::count())->toBe(0);
});

it('retries a failed SMS from the scheduler', function () {
    $smsCalls = 0;
    $this->smsResponse = function () use (&$smsCalls) {
        return ++$smsCalls === 1 ? Http::response('down', 500) : Http::response('<ok/>');
    };

    placeOrder(cashOrder())->assertCreated();
    expect(KioskCheckout::sole()->sms_status)->toBe(SmsStatus::Failed);

    $this->travel(2)->minutes();
    $this->artisan('kiosk:retry')->assertSuccessful();

    expect(KioskCheckout::sole()->sms_status)->toBe(SmsStatus::Sent);
});

it('logs what is missing when the SMS is not set up, and keeps the order', function () {
    config(['services.sms.sender' => null]);
    Log::spy();

    placeOrder(cashOrder())->assertCreated();

    expect(KioskCheckout::sole()->sms_status)->toBe(SmsStatus::Failed);
    Http::assertNotSent(fn (Request $request) => $request->url() === SMS_URL);
    Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context) => $message === 'Kiosk SMS failed'
        && str_contains($context['error'], 'SMS_SENDER missing'));
});

it('does not send an old order’s SMS late', function () {
    $this->smsResponse = fn () => Http::response('down', 500);
    placeOrder(cashOrder())->assertCreated();

    $this->smsResponse = fn () => Http::response('<ok/>');
    $this->travel(31)->minutes();
    $this->artisan('kiosk:retry')->assertSuccessful();

    expect(KioskCheckout::sole()->sms_status)->toBe(SmsStatus::Failed);
});
