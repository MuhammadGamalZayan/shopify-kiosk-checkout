<?php

use App\Enums\CheckoutStatus;
use App\Enums\KitchenStatus;
use App\Enums\PaymentMethod;
use App\Enums\SmsStatus;
use App\Models\Kiosk;
use App\Models\KioskCheckout;
use App\Services\Checkout\ShopifyOrderCreator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

const CASHIER_ORDERS = '/api/kiosk/v1/cashier/orders';
const KITCHEN_ORDERS = '/api/kiosk/v1/kitchen/orders';
const CASHIER_HISTORY = '/api/kiosk/v1/cashier/history';

beforeEach(function () {
    useTestShop();
    $this->travelTo(now()->setTimezone('Africa/Cairo')->setTime(14, 0)->utc());

    $this->kiosk = Kiosk::factory()->create(['name' => 'Kiosk 1', 'branch' => 'Downtown']);
    $this->cashier = Kiosk::factory()->cashier()->create(['branch' => 'Downtown']);
    $this->kitchen = Kiosk::factory()->kitchen()->create(['branch' => 'Downtown']);

    // What Shopify answers for the order, changed per test.
    $this->shopifyOrder = ['cancelledAt' => null, 'displayFinancialStatus' => 'PENDING', 'fulfillmentOrders' => ['nodes' => [['id' => 'gid://shopify/FulfillmentOrder/1', 'status' => 'OPEN']]]];
    $this->userErrors = [];

    Http::fake(function (Request $request) {
        if (str_contains($request->url(), '/admin/oauth/access_token')) {
            return Http::response(['access_token' => 'shpat_test', 'expires_in' => 86399]);
        }

        $query = (string) data_get(json_decode($request->body(), true), 'query');

        return match (true) {
            str_contains($query, 'KioskOrderMarkAsPaid') => Http::response(['data' => ['orderMarkAsPaid' => ['order' => null, 'userErrors' => $this->markPaidErrors ?? $this->userErrors]]]),
            str_contains($query, 'KioskOrderCancel') => Http::response(['data' => ['orderCancel' => ['job' => ['id' => 'gid://shopify/Job/1'], 'orderCancelUserErrors' => $this->userErrors]]]),
            str_contains($query, 'KioskFulfillmentCreate') => Http::response(['data' => ['fulfillmentCreate' => ['fulfillment' => ['id' => 'gid://shopify/Fulfillment/1'], 'userErrors' => $this->userErrors]]]),
            str_contains($query, 'KioskOrderCreate') => Http::response(['data' => ['orderCreate' => ['order' => [
                'id' => 'gid://shopify/Order/7777', 'name' => '#1077', 'createdAt' => now()->toIso8601ZuluString(), 'currentTotalTaxSet' => ['shopMoney' => ['amount' => '0']],
            ], 'userErrors' => []]]]),
            str_contains($query, 'KioskOrderState') => Http::response(['data' => ['order' => ['id' => 'gid://shopify/Order/9001'] + $this->shopifyOrder]]),
            default => Http::response('unexpected request', 500),
        };
    });
});

/**
 * A kiosk order that already exists on Shopify.
 *
 * @param  array<string, mixed>  $attributes
 */
function shopOrder(Kiosk $kiosk, array $attributes = []): KioskCheckout
{
    static $number = 1040;
    $number++;

    $checkout = new KioskCheckout;
    $checkout->forceFill(array_merge([
        'kiosk_id' => $kiosk->id,
        'idempotency_key' => (string) Str::uuid(),
        'payment_method' => PaymentMethod::Cash,
        'status' => CheckoutStatus::Completed,
        'customer_name' => 'Ahmed Ali',
        'customer_phone' => '01012345678',
        'lines' => [[
            'variant_id' => 222, 'quantity' => 2, 'title' => 'Gelato cup', 'variant_title' => 'Medium / Pistachio',
            'unit_price' => 15000, 'line_total' => 30000, 'properties' => [], 'note' => 'no sauce',
        ]],
        'total' => 30000,
        'currency' => 'EGP',
        'shopify_order_id' => "gid://shopify/Order/{$number}",
        'shopify_order_name' => "#{$number}",
        'order_created_at' => now(),
        'sms_status' => SmsStatus::Sent,
    ], $attributes))->save();

    return $checkout;
}

function staffGet(Kiosk $account, string $path, array $query = [])
{
    // Extra query parameters are part of what Shopify signs.
    return test()->getJson(kioskProxyUrl($account, $path, $query));
}

function staffPost(Kiosk $account, string $path, array $body = [])
{
    return test()->postJson(kioskProxyUrl($account, $path), $body);
}

// Roles

it('keeps each account to its own screen', function () {
    staffGet($this->kiosk, CASHIER_ORDERS)->assertForbidden();
    staffGet($this->kitchen, CASHIER_ORDERS)->assertForbidden();
    staffGet($this->kiosk, KITCHEN_ORDERS)->assertForbidden();
    staffGet($this->cashier, KITCHEN_ORDERS)->assertForbidden();

    staffPost($this->cashier, '/api/kiosk/v1/checkouts', [])->assertForbidden();
    staffPost($this->kitchen, '/api/kiosk/v1/checkouts', [])->assertForbidden();

    staffGet($this->cashier, '/api/kiosk/v1/session')->assertOk()->assertJsonPath('data.role', 'cashier');
});

it('refuses staff requests that did not come through the signed App Proxy', function () {
    $this->getJson(CASHIER_ORDERS.'?logged_in_customer_id='.$this->cashier->shopify_customer_id)->assertUnauthorized();
});

// Cashier

it('shows the cashier only the cash orders of its branch still waiting for payment', function () {
    $waiting = shopOrder($this->kiosk, ['order_tax' => 3684]);
    shopOrder($this->kiosk, ['payment_method' => PaymentMethod::Card, 'paid_at' => now()]);
    shopOrder($this->kiosk, ['cash_paid_at' => now()]);
    shopOrder($this->kiosk, ['cancelled_at' => now(), 'status' => CheckoutStatus::Cancelled]);
    shopOrder($this->kiosk, ['status' => CheckoutStatus::Failed, 'shopify_order_id' => null, 'shopify_order_name' => null]);
    shopOrder(Kiosk::factory()->create(['branch' => 'Uptown']));

    staffGet($this->cashier, CASHIER_ORDERS)
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $waiting->uuid)
        ->assertJsonPath('data.0.number', $waiting->shopify_order_name)
        ->assertJsonPath('data.0.customer.phone', '01012345678')
        ->assertJsonPath('data.0.lines.0.variant_title', 'Medium / Pistachio')
        ->assertJsonPath('data.0.lines.0.note', 'no sauce')
        ->assertJsonPath('data.0.total.formatted', '300 EGP')
        ->assertJsonPath('data.0.tax.amount', 3684);
});

it('takes the money for a cash order and sends it to the kitchen, leaving Shopify pending', function () {
    $order = shopOrder($this->kiosk);

    staffPost($this->cashier, CASHIER_ORDERS."/{$order->uuid}/paid")
        ->assertOk()
        ->assertJsonPath('data.paid', true)
        ->assertJsonPath('data.kitchen_status', 'new');

    $order->refresh();
    expect($order->cash_paid_at)->not->toBeNull()
        ->and($order->cashier_id)->toBe($this->cashier->id)
        ->and($order->kitchen_status)->toBe(KitchenStatus::New);

    // Shopify is marked paid only when the kitchen completes the order.
    Http::assertNothingSent();
});

it('cancels a cash order on Shopify, restocked, and keeps it out of the kitchen', function () {
    $order = shopOrder($this->kiosk);

    staffPost($this->cashier, CASHIER_ORDERS."/{$order->uuid}/cancel")->assertOk();

    $order->refresh();
    expect($order->status)->toBe(CheckoutStatus::Cancelled)
        ->and($order->cancelled_at)->not->toBeNull()
        ->and($order->kitchen_status)->toBeNull();

    Http::assertSent(function (Request $request) use ($order) {
        $body = json_decode($request->body(), true);

        return str_contains($body['query'] ?? '', 'KioskOrderCancel')
            && str_contains($body['query'], 'restock: true')
            && $body['variables']['orderId'] === $order->shopify_order_id;
    });

    staffGet($this->cashier, CASHIER_ORDERS)->assertJsonCount(0, 'data');
    staffGet($this->kitchen, KITCHEN_ORDERS)->assertJsonCount(0, 'data');
});

it('settles an order only once, whoever presses first', function () {
    $order = shopOrder($this->kiosk);

    staffPost($this->cashier, CASHIER_ORDERS."/{$order->uuid}/paid")->assertOk();
    staffPost($this->cashier, CASHIER_ORDERS."/{$order->uuid}/cancel")
        ->assertStatus(409)
        ->assertJsonPath('code', 'already_handled');

    expect($order->refresh()->cancelled_at)->toBeNull();
});

it('leaves the order waiting when Shopify refuses the change', function () {
    $order = shopOrder($this->kiosk);
    $this->userErrors = [['field' => ['orderId'], 'message' => 'Cannot cancel.', 'code' => 'INVALID']];

    staffPost($this->cashier, CASHIER_ORDERS."/{$order->uuid}/cancel")
        ->assertStatus(502)
        ->assertJsonPath('code', 'shopify_failed');

    expect($order->refresh()->cancelled_at)->toBeNull();
    staffGet($this->cashier, CASHIER_ORDERS)->assertJsonCount(1, 'data');
});

it('does not let a cashier touch another branch\'s orders, or card orders the kitchen kept', function () {
    $otherBranch = shopOrder(Kiosk::factory()->create(['branch' => 'Uptown']));
    $card = shopOrder($this->kiosk, ['payment_method' => PaymentMethod::Card, 'paid_at' => now()]);
    $card->sendToKitchen();
    $card->save();

    staffPost($this->cashier, CASHIER_ORDERS."/{$otherBranch->uuid}/paid")->assertNotFound();
    staffPost($this->cashier, CASHIER_ORDERS."/{$card->uuid}/cancel")->assertStatus(409)->assertJsonPath('code', 'already_handled');
    staffPost($this->cashier, CASHIER_ORDERS."/{$card->uuid}/paid")->assertStatus(409);

    Http::assertNothingSent();
});

// Kitchen

it('shows the kitchen today\'s paid orders of its branch', function () {
    $card = shopOrder($this->kiosk, ['payment_method' => PaymentMethod::Card, 'paid_at' => now()]);
    $card->sendToKitchen();
    $card->save();
    $cash = shopOrder($this->kiosk, ['cash_paid_at' => now()]);
    $cash->sendToKitchen();
    $cash->save();
    shopOrder($this->kiosk); // waiting at the cashier
    $otherBranch = shopOrder(Kiosk::factory()->create(['branch' => 'Uptown']));
    $otherBranch->sendToKitchen();
    $otherBranch->save();

    staffGet($this->kitchen, KITCHEN_ORDERS)
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.id', $card->uuid)
        ->assertJsonPath('data.0.kitchen_status', 'new')
        ->assertJsonPath('data.1.id', $cash->uuid);

    staffGet($this->kitchen, KITCHEN_ORDERS, ['from' => now()->subDays(3)->toDateString(), 'to' => now()->subDay()->toDateString()])
        ->assertJsonCount(0, 'data');
});

it('puts a card order on the kitchen board as soon as its Shopify order exists', function () {
    $order = shopOrder($this->kiosk, ['payment_method' => PaymentMethod::Card, 'status' => CheckoutStatus::Paid, 'paid_at' => now(), 'shopify_order_id' => null, 'shopify_order_name' => null]);

    Http::fake(['*' => Http::response(['data' => ['orderCreate' => ['order' => [
        'id' => 'gid://shopify/Order/7777', 'name' => '#1077', 'createdAt' => now()->toIso8601ZuluString(), 'currentTotalTaxSet' => ['shopMoney' => ['amount' => '0']],
    ], 'userErrors' => []]]])]);

    app(ShopifyOrderCreator::class)->create($order->load('kiosk'));

    expect($order->refresh()->kitchen_status)->toBe(KitchenStatus::New);
});

it('moves an order across the board, forward and back', function () {
    $order = shopOrder($this->kiosk, ['cash_paid_at' => now()]);
    $order->sendToKitchen();
    $order->save();

    staffPost($this->kitchen, KITCHEN_ORDERS."/{$order->uuid}/status", ['status' => 'in_progress'])->assertOk()->assertJsonPath('data.kitchen_status', 'in_progress');
    staffPost($this->kitchen, KITCHEN_ORDERS."/{$order->uuid}/status", ['status' => 'new'])->assertOk()->assertJsonPath('data.kitchen_status', 'new');
    staffPost($this->kitchen, KITCHEN_ORDERS."/{$order->uuid}/status", ['status' => 'ready'])->assertOk();

    Http::assertNothingSent();
});

it('marks a cash order paid and fulfils it on Shopify when it is completed, and never moves it back', function () {
    $order = shopOrder($this->kiosk, ['cash_paid_at' => now()]);
    $order->sendToKitchen();
    $order->save();

    staffPost($this->kitchen, KITCHEN_ORDERS."/{$order->uuid}/status", ['status' => 'completed'])->assertOk();

    expect($order->refresh()->kitchen_status)->toBe(KitchenStatus::Completed)
        ->and($order->fulfilled_at)->not->toBeNull();
    Http::assertSent(fn (Request $request) => str_contains($request->body(), 'KioskOrderMarkAsPaid')
        && data_get(json_decode($request->body(), true), 'variables.input.id') === $order->shopify_order_id);
    Http::assertSent(fn (Request $request) => str_contains($request->body(), 'KioskFulfillmentCreate')
        && data_get(json_decode($request->body(), true), 'variables.fulfillment.lineItemsByFulfillmentOrder.0.fulfillmentOrderId') === 'gid://shopify/FulfillmentOrder/1');

    staffPost($this->kitchen, KITCHEN_ORDERS."/{$order->uuid}/status", ['status' => 'ready'])
        ->assertStatus(409)
        ->assertJsonPath('code', 'already_completed');
});

it('keeps the order in its column when Shopify refuses to fulfil it', function () {
    $order = shopOrder($this->kiosk, ['cash_paid_at' => now()]);
    $order->sendToKitchen();
    $order->save();
    $this->userErrors = [['field' => ['fulfillment'], 'message' => 'Fulfillment order is closed.']];

    staffPost($this->kitchen, KITCHEN_ORDERS."/{$order->uuid}/status", ['status' => 'completed'])->assertStatus(502);

    expect($order->refresh()->kitchen_status)->toBe(KitchenStatus::New);
});

it('only moves paid orders of its own branch to known columns', function () {
    $waiting = shopOrder($this->kiosk);
    $otherBranch = shopOrder(Kiosk::factory()->create(['branch' => 'Uptown']), ['cash_paid_at' => now()]);
    $otherBranch->sendToKitchen();
    $otherBranch->save();

    staffPost($this->kitchen, KITCHEN_ORDERS."/{$waiting->uuid}/status", ['status' => 'ready'])->assertNotFound();
    staffPost($this->kitchen, KITCHEN_ORDERS."/{$otherBranch->uuid}/status", ['status' => 'ready'])->assertNotFound();
    staffPost($this->kitchen, KITCHEN_ORDERS."/{$waiting->uuid}/status", ['status' => 'eaten'])->assertUnprocessable();
});

it('only fulfils a card order on completion (it is already paid)', function () {
    $order = shopOrder($this->kiosk, ['payment_method' => PaymentMethod::Card, 'paid_at' => now()]);
    $order->sendToKitchen();
    $order->save();

    staffPost($this->kitchen, KITCHEN_ORDERS."/{$order->uuid}/status", ['status' => 'completed'])->assertOk();

    Http::assertNotSent(fn (Request $request) => str_contains($request->body(), 'KioskOrderMarkAsPaid'));
    Http::assertSent(fn (Request $request) => str_contains($request->body(), 'KioskFulfillmentCreate'));
});

it('completes a cash order someone already marked as paid in Shopify admin', function () {
    $order = shopOrder($this->kiosk, ['cash_paid_at' => now()]);
    $order->sendToKitchen();
    $order->save();
    $this->shopifyOrder['displayFinancialStatus'] = 'PAID';
    $this->markPaidErrors = [['field' => ['id'], 'message' => 'Order cannot be marked as paid.']];

    staffPost($this->kitchen, KITCHEN_ORDERS."/{$order->uuid}/status", ['status' => 'completed'])->assertOk();

    expect($order->refresh()->kitchen_status)->toBe(KitchenStatus::Completed);
});

// Sent back to the cashier

it('lets the kitchen send an order back to the cashier, but not a completed one', function () {
    $order = shopOrder($this->kiosk, ['cash_paid_at' => now()]);
    $order->sendToKitchen();
    $order->save();

    staffPost($this->kitchen, KITCHEN_ORDERS."/{$order->uuid}/send-to-cashier")
        ->assertOk()
        ->assertJsonPath('data.kitchen_status', null);

    expect($order->refresh()->returned_at)->not->toBeNull();
    staffGet($this->kitchen, KITCHEN_ORDERS)->assertJsonCount(0, 'data');
    staffGet($this->cashier, CASHIER_ORDERS)
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $order->uuid)
        ->assertJsonPath('data.0.paid', true)
        ->assertJsonPath('data.0.returned_at', $order->returned_at->toIso8601ZuluString());

    $done = shopOrder($this->kiosk, ['cash_paid_at' => now(), 'kitchen_status' => KitchenStatus::Completed]);
    staffPost($this->kitchen, KITCHEN_ORDERS."/{$done->uuid}/send-to-cashier")->assertStatus(409)->assertJsonPath('code', 'already_completed');

    Http::assertNothingSent();
});

it('returns an order the kitchen sent back to the kitchen as a new order', function () {
    $order = shopOrder($this->kiosk, ['cash_paid_at' => now(), 'returned_at' => now()]);

    staffPost($this->cashier, CASHIER_ORDERS."/{$order->uuid}/return")
        ->assertOk()
        ->assertJsonPath('data.kitchen_status', 'new')
        ->assertJsonPath('data.returned_at', null);

    staffGet($this->cashier, CASHIER_ORDERS)->assertJsonCount(0, 'data');
    staffGet($this->kitchen, KITCHEN_ORDERS)->assertJsonCount(1, 'data');
    staffPost($this->cashier, CASHIER_ORDERS."/{$order->uuid}/return")->assertStatus(409);
    staffPost($this->cashier, CASHIER_ORDERS."/{$order->uuid}/paid")->assertStatus(409);

    Http::assertNothingSent();
});

it('cancels a sent-back cash order without a refund (Shopify never had it as paid)', function () {
    $order = shopOrder($this->kiosk, ['cash_paid_at' => now(), 'returned_at' => now()]);

    staffPost($this->cashier, CASHIER_ORDERS."/{$order->uuid}/cancel")->assertOk()->assertJsonPath('data.closed', 'cancelled');

    expect($order->refresh()->refunded_at)->toBeNull();
    Http::assertSent(fn (Request $request) => str_contains($request->body(), 'KioskOrderCancel')
        && data_get(json_decode($request->body(), true), 'variables.refund') === false);
});

it('refunds a sent-back card order on Shopify, restocked', function () {
    $order = shopOrder($this->kiosk, ['payment_method' => PaymentMethod::Card, 'paid_at' => now(), 'returned_at' => now()]);

    staffPost($this->cashier, CASHIER_ORDERS."/{$order->uuid}/cancel")->assertOk()->assertJsonPath('data.closed', 'refunded');

    $order->refresh();
    expect($order->status)->toBe(CheckoutStatus::Cancelled)
        ->and($order->refunded_at)->not->toBeNull();
    Http::assertSent(function (Request $request) {
        $body = json_decode($request->body(), true);

        return str_contains($body['query'] ?? '', 'KioskOrderCancel')
            && str_contains($body['query'], 'originalPaymentMethodsRefund: $refund')
            && str_contains($body['query'], 'restock: true')
            && $body['variables']['refund'] === true;
    });
});

// History

it('lists the branch\'s closed orders by date, payment and status', function () {
    $completedCash = shopOrder($this->kiosk, ['cash_paid_at' => now(), 'kitchen_status' => KitchenStatus::Completed, 'fulfilled_at' => now()->subMinutes(10)]);
    $completedCard = shopOrder($this->kiosk, ['payment_method' => PaymentMethod::Card, 'paid_at' => now(), 'kitchen_status' => KitchenStatus::Completed, 'fulfilled_at' => now()->subMinutes(5)]);
    $cancelled = shopOrder($this->kiosk, ['status' => CheckoutStatus::Cancelled, 'cancelled_at' => now()->subMinutes(90)]);
    $refunded = shopOrder($this->kiosk, ['payment_method' => PaymentMethod::Card, 'paid_at' => now(), 'status' => CheckoutStatus::Cancelled, 'cancelled_at' => now()->subDay(), 'refunded_at' => now()->subDay()]);
    shopOrder($this->kiosk); // still open
    shopOrder($this->kiosk, ['cash_paid_at' => now(), 'kitchen_status' => KitchenStatus::Ready]); // still open
    shopOrder(Kiosk::factory()->create(['branch' => 'Uptown']), ['status' => CheckoutStatus::Cancelled, 'cancelled_at' => now()]);

    staffGet($this->cashier, CASHIER_HISTORY)
        ->assertOk()
        ->assertJsonCount(3, 'data')
        ->assertJsonPath('data.0.id', $completedCard->uuid)
        ->assertJsonPath('data.0.closed', 'completed')
        ->assertJsonPath('data.1.id', $completedCash->uuid)
        ->assertJsonPath('data.2.id', $cancelled->uuid)
        ->assertJsonPath('data.2.closed', 'cancelled');

    staffGet($this->cashier, CASHIER_HISTORY, ['range' => 'last_hour'])->assertJsonCount(2, 'data');
    staffGet($this->cashier, CASHIER_HISTORY, ['payment' => 'cash'])->assertJsonCount(2, 'data');
    staffGet($this->cashier, CASHIER_HISTORY, ['status' => 'cancelled'])->assertJsonCount(1, 'data');
    staffGet($this->cashier, CASHIER_HISTORY, ['range' => 'yesterday'])
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $refunded->uuid)
        ->assertJsonPath('data.0.closed', 'refunded');
    staffGet($this->cashier, CASHIER_HISTORY, ['range' => 'last_30_days', 'payment' => 'card,cash', 'status' => 'completed,cancelled'])->assertJsonCount(4, 'data');
    staffGet($this->cashier, CASHIER_HISTORY, ['range' => 'forever'])->assertUnprocessable();
});

it('finds a closed order by number whatever the filters say', function () {
    $old = shopOrder($this->kiosk, ['payment_method' => PaymentMethod::Card, 'paid_at' => now()->subDays(60), 'status' => CheckoutStatus::Cancelled, 'cancelled_at' => now()->subDays(60), 'refunded_at' => now()->subDays(60)]);
    $open = shopOrder($this->kiosk);

    $number = ltrim($old->shopify_order_name, '#');
    staffGet($this->cashier, CASHIER_HISTORY, ['number' => $number, 'payment' => 'cash', 'status' => 'completed', 'range' => 'last_hour'])
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $old->uuid);

    staffGet($this->cashier, CASHIER_HISTORY, ['number' => ltrim($open->shopify_order_name, '#')])->assertJsonCount(0, 'data');
    staffGet($this->kitchen, CASHIER_HISTORY)->assertForbidden();
});
