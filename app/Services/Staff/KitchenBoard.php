<?php

namespace App\Services\Staff;

use App\Enums\KitchenStatus;
use App\Enums\PaymentMethod;
use App\Exceptions\StaffActionRefused;
use App\Models\KioskCheckout;
use App\Services\Shopify\ShopifyException;
use App\Services\Shopify\ShopifyOrderActions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Moves an order across the kitchen board. Any column may follow any other
 * (columns can be hidden in the theme editor), except that Completed is final:
 * the customer has the order, so a cash order is marked paid on Shopify and every
 * order is fulfilled there; nothing moves it back.
 *
 * Before Completed the kitchen can send an order back to the cashier (it leaves
 * the board); the cashier returns it to the kitchen or cancels it.
 */
class KitchenBoard
{
    public function __construct(private readonly ShopifyOrderActions $shopify) {}

    public function move(KioskCheckout $checkout, KitchenStatus $to): KioskCheckout
    {
        return $this->locked($checkout, function (KioskCheckout $checkout) use ($to): KioskCheckout {
            $this->ensureOnBoard($checkout);

            if ($checkout->kitchen_status === $to) {
                return $checkout;
            }

            if ($to->isFinal()) {
                $this->completeOnShopify($checkout);
                $checkout->forceFill(['fulfilled_at' => now()]);
            }

            $checkout->forceFill(['kitchen_status' => $to, 'kitchen_updated_at' => now()])->save();

            return $checkout;
        });
    }

    public function sendToCashier(KioskCheckout $checkout): KioskCheckout
    {
        return $this->locked($checkout, function (KioskCheckout $checkout): KioskCheckout {
            $this->ensureOnBoard($checkout);

            $checkout->forceFill([
                'kitchen_status' => null,
                'kitchen_updated_at' => now(),
                'returned_at' => now(),
            ])->save();

            return $checkout;
        });
    }

    /**
     * On the board and not completed.
     */
    private function ensureOnBoard(KioskCheckout $checkout): void
    {
        if ($checkout->kitchen_status === null) {
            throw new StaffActionRefused('not_in_kitchen', 'This order is not in the kitchen.', 404);
        }

        if ($checkout->kitchen_status->isFinal()) {
            throw new StaffActionRefused('already_completed', "Order {$checkout->shopify_order_name} is completed and can’t be moved back.");
        }
    }

    private function completeOnShopify(KioskCheckout $checkout): void
    {
        try {
            if ($checkout->payment_method === PaymentMethod::Cash) {
                $this->shopify->markAsPaid($checkout->shopify_order_id);
            }

            $this->shopify->fulfil($checkout->shopify_order_id);
        } catch (ShopifyException $exception) {
            Log::error('Kiosk kitchen could not complete the order on Shopify', [
                'checkout' => $checkout->uuid,
                'error' => $exception->getMessage(),
                'details' => $exception->details,
            ]);

            throw StaffActionRefused::shopifyFailed();
        }
    }

    /**
     * @param  callable(KioskCheckout): KioskCheckout  $action
     */
    private function locked(KioskCheckout $checkout, callable $action): KioskCheckout
    {
        return Cache::lock("kiosk-staff:{$checkout->id}", 30)->block(15, function () use ($checkout, $action): KioskCheckout {
            $checkout->refresh();

            return $action($checkout);
        });
    }
}
