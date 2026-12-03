<?php

namespace App\Services\Checkout;

use App\Enums\CheckoutStatus;
use App\Enums\PaymentMethod;
use App\Models\KioskCheckout;
use App\Services\Shopify\ShopifyAdmin;
use App\Services\Shopify\ShopifyException;
use App\Support\Money;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Creates the Shopify order for a checkout, exactly once.
 *
 * - One creator at a time per checkout (cache lock), so the request and the retry
 *   cron can't both create it.
 * - The checkout uuid is sent as the order's sourceIdentifier. Before any retry the
 *   order is looked up by it first: if an earlier attempt reached Shopify but the
 *   answer got lost, that order is adopted instead of creating a second one.
 * - orderCreate is never retried automatically inside one attempt.
 */
class ShopifyOrderCreator
{
    private const ORDER_FIELDS = 'id name createdAt currentTotalTaxSet { shopMoney { amount } }';

    private const CREATE_MUTATION = <<<'GRAPHQL'
        mutation KioskOrderCreate($order: OrderCreateOrderInput!, $options: OrderCreateOptionsInput) {
          orderCreate(order: $order, options: $options) {
            order { %s }
            userErrors { field message }
          }
        }
        GRAPHQL;

    private const FIND_QUERY = <<<'GRAPHQL'
        query KioskOrderBySource($query: String!) {
          orders(first: 1, query: $query) { nodes { %s } }
        }
        GRAPHQL;

    public function __construct(private readonly ShopifyAdmin $shopify) {}

    /**
     * @throws ShopifyException when the order could not be created this time
     */
    public function create(KioskCheckout $checkout): KioskCheckout
    {
        return Cache::lock("kiosk-order:{$checkout->id}", 60)->block(30, function () use ($checkout): KioskCheckout {
            $checkout->refresh();

            if ($checkout->hasShopifyOrder()) {
                return $checkout;
            }

            $isRetry = $checkout->order_attempts > 0;
            $checkout->forceFill(['order_attempts' => $checkout->order_attempts + 1])->save();

            try {
                $order = ($isRetry ? $this->findExisting($checkout) : null) ?? $this->createOrder($checkout);
            } catch (ShopifyException $exception) {
                $checkout->forceFill(['last_order_error' => $exception->getMessage()])->save();
                Log::error('Kiosk Shopify order failed', [
                    'checkout' => $checkout->uuid,
                    'attempt' => $checkout->order_attempts,
                    'retryable' => $exception->retryable,
                    'error' => $exception->getMessage(),
                    'details' => $exception->details,
                ]);

                throw $exception;
            }

            // A card order is already paid: it goes straight to the kitchen.
            // A cash order waits for the cashier (CashierDesk::markPaid).
            if ($checkout->payment_method === PaymentMethod::Card && $checkout->kitchen_status === null) {
                $checkout->sendToKitchen();
            }

            $checkout->forceFill([
                'status' => CheckoutStatus::Completed,
                'shopify_order_id' => $order['id'],
                'shopify_order_name' => $order['name'],
                'order_created_at' => $order['createdAt'],
                'order_tax' => Money::fromDecimal((string) data_get($order, 'currentTotalTaxSet.shopMoney.amount', '0')),
                'last_order_error' => null,
                'error_code' => null,
                'error_message' => null,
            ])->save();

            return $checkout;
        });
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findExisting(KioskCheckout $checkout): ?array
    {
        $data = $this->shopify->query(sprintf(self::FIND_QUERY, self::ORDER_FIELDS), [
            'query' => 'source_identifier:'.$checkout->uuid,
        ]);

        return data_get($data, 'orders.nodes.0');
    }

    /**
     * @return array<string, mixed>
     */
    private function createOrder(KioskCheckout $checkout): array
    {
        $data = $this->shopify->mutate(sprintf(self::CREATE_MUTATION, self::ORDER_FIELDS), [
            'order' => $this->orderInput($checkout),
            'options' => [
                'inventoryBehaviour' => 'DECREMENT_OBEYING_POLICY',
                'sendReceipt' => false,
                'sendFulfillmentReceipt' => false,
            ],
        ]);

        $userErrors = data_get($data, 'orderCreate.userErrors', []);
        $order = data_get($data, 'orderCreate.order');

        if (! empty($userErrors) || ! is_array($order)) {
            throw new ShopifyException('Shopify refused the order.', details: (array) $userErrors);
        }

        return $order;
    }

    /**
     * @return array<string, mixed>
     */
    private function orderInput(KioskCheckout $checkout): array
    {
        $currency = $checkout->currency;
        $isCard = $checkout->payment_method === PaymentMethod::Card;
        $kiosk = $checkout->kiosk;
        $money = fn (int $minor): array => ['shopMoney' => ['amount' => Money::toDecimal($minor), 'currencyCode' => $currency]];

        $input = [
            'currency' => $currency,
            'sourceIdentifier' => $checkout->uuid,
            'customer' => ['toAssociate' => ['id' => "gid://shopify/Customer/{$kiosk->shopify_customer_id}"]],
            'financialStatus' => $isCard ? 'PAID' : 'PENDING',
            'tags' => array_values(array_unique([
                ...config('kiosk.order_tags'),
                $isCard ? 'Card' : 'Cash',
                $kiosk->branch,
            ])),
            'note' => sprintf("Kiosk order — %s (%s)\nCustomer: %s, %s", $kiosk->branch, $kiosk->name, $checkout->customer_name, $checkout->customer_phone),
            'customAttributes' => [
                ['key' => 'Customer name', 'value' => $checkout->customer_name],
                ['key' => 'Customer phone', 'value' => $checkout->customer_phone],
                ['key' => 'Branch', 'value' => $kiosk->branch],
                ['key' => 'Kiosk', 'value' => $kiosk->name],
                ['key' => 'Payment', 'value' => $isCard ? 'Card (card machine)' : 'Cash at the cashier'],
            ],
            'lineItems' => array_map(fn (array $line): array => [
                'variantId' => "gid://shopify/ProductVariant/{$line['variant_id']}",
                'quantity' => $line['quantity'],
                'priceSet' => $money($line['unit_price']),
                'properties' => $this->lineProperties($line),
            ], $checkout->lines),
        ];

        if ($checkout->discount_total > 0) {
            // orderCreate takes one discount for the whole order (no per-line or automatic
            // discounts), so Shopify's discounts go in as one amount under the coupon's name.
            // The lines keep their full prices; each discount is listed in the note.
            $input['discountCode'] = ['itemFixedDiscountCode' => [
                'code' => mb_substr($this->discountName($checkout), 0, 255),
                'amountSet' => $money($checkout->discount_total),
            ]];
            $input['note'] .= PHP_EOL.'Discounts: '.implode('; ', array_map(
                fn (array $discount): string => $discount['label'].' −'.Money::format($discount['amount'], $currency),
                $checkout->discounts ?? [],
            ));

            if ($checkout->discount_code !== null) {
                $input['customAttributes'][] = ['key' => 'Coupon', 'value' => $checkout->discount_code];
            }
        }

        if ($isCard) {
            $input['transactions'] = [[
                'kind' => 'SALE',
                'status' => 'SUCCESS',
                'gateway' => 'Paymob card machine',
                'amountSet' => $money($checkout->total),
                'authorizationCode' => (string) $checkout->paymob_transaction_id,
            ]];
        }

        $vatRate = (float) config('kiosk.vat_rate');
        if ($vatRate > 0) {
            $net = (int) round($checkout->total * 100 / (100 + $vatRate));
            $input['taxesIncluded'] = true;
            $input['taxLines'] = [[
                'title' => 'VAT',
                'rate' => (string) round($vatRate / 100, 4),
                'priceSet' => $money($checkout->total - $net),
            ]];
        }

        return $input;
    }

    /**
     * The coupon, else the automatic discounts' titles.
     */
    private function discountName(KioskCheckout $checkout): string
    {
        if ($checkout->discount_code !== null) {
            return $checkout->discount_code;
        }

        $titles = array_column($checkout->discounts ?? [], 'label');

        return $titles === [] ? 'Kiosk discount' : implode(' + ', $titles);
    }

    /**
     * @param  array<string, mixed>  $line
     * @return list<array{name: string, value: string}>
     */
    private function lineProperties(array $line): array
    {
        $properties = [];
        foreach ($line['properties'] ?? [] as $name => $value) {
            $properties[] = ['name' => (string) $name, 'value' => (string) $value];
        }

        if (! empty($line['note'])) {
            $properties[] = ['name' => 'Note', 'value' => (string) $line['note']];
        }

        return $properties;
    }
}
