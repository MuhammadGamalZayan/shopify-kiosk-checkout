<?php

namespace App\Services\Shopify;

/**
 * What staff do to an existing Shopify order: mark it paid, cancel it, fulfil it.
 *
 * Each action is safe to repeat: when Shopify refuses one, the order is read back
 * and, if it is already in the wanted state (done earlier, or by hand in Shopify
 * admin), that counts as success.
 *
 * Scopes: write_orders (paid, cancel) and write_merchant_managed_fulfillment_orders
 * (fulfil).
 */
class ShopifyOrderActions
{
    private const MARK_AS_PAID = <<<'GRAPHQL'
        mutation KioskOrderMarkAsPaid($input: OrderMarkAsPaidInput!) {
          orderMarkAsPaid(input: $input) {
            order { id displayFinancialStatus }
            userErrors { field message }
          }
        }
        GRAPHQL;

    private const CANCEL = <<<'GRAPHQL'
        mutation KioskOrderCancel($orderId: ID!, $refund: Boolean!, $staffNote: String) {
          orderCancel(orderId: $orderId, reason: CUSTOMER, restock: true, notifyCustomer: false, refundMethod: { originalPaymentMethodsRefund: $refund }, staffNote: $staffNote) {
            job { id }
            orderCancelUserErrors { field message code }
          }
        }
        GRAPHQL;

    private const ORDER_STATE = <<<'GRAPHQL'
        query KioskOrderState($id: ID!) {
          order(id: $id) {
            id
            cancelledAt
            displayFinancialStatus
            displayFulfillmentStatus
            fulfillmentOrders(first: 10) { nodes { id status } }
          }
        }
        GRAPHQL;

    private const FULFIL = <<<'GRAPHQL'
        mutation KioskFulfillmentCreate($fulfillment: FulfillmentInput!) {
          fulfillmentCreate(fulfillment: $fulfillment) {
            fulfillment { id status }
            userErrors { field message }
          }
        }
        GRAPHQL;

    /** Fulfillment orders that still have something to hand over. */
    private const OPEN_FULFILLMENT_ORDERS = ['OPEN', 'IN_PROGRESS'];

    public function __construct(private readonly ShopifyAdmin $shopify) {}

    /**
     * @throws ShopifyException
     */
    public function markAsPaid(string $orderId): void
    {
        $data = $this->shopify->mutate(self::MARK_AS_PAID, ['input' => ['id' => $orderId]]);
        $errors = data_get($data, 'orderMarkAsPaid.userErrors', []);

        if (empty($errors) || data_get($this->state($orderId), 'displayFinancialStatus') === 'PAID') {
            return;
        }

        throw new ShopifyException('Shopify did not mark the order as paid.', details: (array) $errors);
    }

    /**
     * Cancels and restocks. With $refund, Shopify also records a refund of what was paid
     * (a card order paid on the card machine: the gateway is manual, so no money moves —
     * the cashier hands it back in cash). Shopify finishes the cancellation in the
     * background (a job); an accepted request is enough here.
     *
     * @throws ShopifyException
     */
    public function cancel(string $orderId, string $staffNote, bool $refund = false): void
    {
        $data = $this->shopify->mutate(self::CANCEL, [
            'orderId' => $orderId,
            'refund' => $refund,
            'staffNote' => mb_substr($staffNote, 0, 255),
        ]);
        $errors = data_get($data, 'orderCancel.orderCancelUserErrors', []);

        if (empty($errors) || data_get($this->state($orderId), 'cancelledAt') !== null) {
            return;
        }

        throw new ShopifyException('Shopify did not cancel the order.', details: (array) $errors);
    }

    /**
     * Fulfils everything still open on the order (the customer has it in hand).
     *
     * @throws ShopifyException
     */
    public function fulfil(string $orderId): void
    {
        $open = collect(data_get($this->state($orderId), 'fulfillmentOrders.nodes', []))
            ->filter(fn (array $node): bool => in_array($node['status'] ?? '', self::OPEN_FULFILLMENT_ORDERS, true));

        foreach ($open as $fulfillmentOrder) {
            $data = $this->shopify->mutate(self::FULFIL, ['fulfillment' => [
                'lineItemsByFulfillmentOrder' => [['fulfillmentOrderId' => $fulfillmentOrder['id']]],
                'notifyCustomer' => false,
            ]]);

            $errors = data_get($data, 'fulfillmentCreate.userErrors', []);
            if (! empty($errors)) {
                throw new ShopifyException('Shopify did not fulfil the order.', details: (array) $errors);
            }
        }
    }

    /**
     * @return array<string, mixed>
     *
     * @throws ShopifyException
     */
    private function state(string $orderId): array
    {
        $order = data_get($this->shopify->query(self::ORDER_STATE, ['id' => $orderId]), 'order');

        if (! is_array($order)) {
            throw new ShopifyException('The order was not found on Shopify.');
        }

        return $order;
    }
}
