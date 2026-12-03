<?php

namespace App\Services\Staff;

use App\Enums\CheckoutStatus;
use App\Enums\PaymentMethod;
use App\Exceptions\StaffActionRefused;
use App\Models\Kiosk;
use App\Models\KioskCheckout;
use App\Services\Shopify\ShopifyException;
use App\Services\Shopify\ShopifyOrderActions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * The cashier's buttons.
 *
 * A new cash order (Pending on Shopify):
 *   Paid:   the money is in the drawer; the order joins the kitchen board. Shopify is
 *           marked paid only when the kitchen completes it (KitchenBoard).
 *   Cancel: cancelled and restocked on Shopify; it never reaches the kitchen.
 *
 * An order the kitchen sent back (cash or card):
 *   Return to kitchen: back on the board, in New.
 *   Cancel (cash) / Refund (card): cancelled and restocked on Shopify; a card order is
 *           also refunded there (the cashier gives the money back in cash).
 *
 * Shopify is changed first and our row only after it agreed, under a lock per order,
 * so two presses (or two cashiers) can't both act on it.
 */
class CashierDesk
{
    public function __construct(private readonly ShopifyOrderActions $shopify) {}

    public function markPaid(KioskCheckout $checkout, Kiosk $cashier): KioskCheckout
    {
        return $this->settle($checkout, function (KioskCheckout $checkout) use ($cashier): void {
            if (! $checkout->isAwaitingCashier()) {
                throw $this->alreadyHandled($checkout);
            }

            $checkout->sendToKitchen();
            $checkout->forceFill(['cash_paid_at' => now(), 'cashier_id' => $cashier->id])->save();
        });
    }

    public function returnToKitchen(KioskCheckout $checkout, Kiosk $cashier): KioskCheckout
    {
        return $this->settle($checkout, function (KioskCheckout $checkout) use ($cashier): void {
            if (! $checkout->isReturnedToCashier()) {
                throw $this->alreadyHandled($checkout);
            }

            $checkout->sendToKitchen();
            $checkout->forceFill(['cashier_id' => $cashier->id])->save();
        });
    }

    /**
     * Cancels a new cash order or one the kitchen sent back; refunds a card order.
     */
    public function cancel(KioskCheckout $checkout, Kiosk $cashier): KioskCheckout
    {
        return $this->settle($checkout, function (KioskCheckout $checkout) use ($cashier): void {
            if (! $checkout->isAwaitingCashier() && ! $checkout->isReturnedToCashier()) {
                throw $this->alreadyHandled($checkout);
            }

            $refund = $checkout->payment_method === PaymentMethod::Card;
            $note = $refund
                ? "Refunded in cash at the cashier ({$cashier->branch})."
                : "Cancelled at the cashier ({$cashier->branch}).";

            $this->shopify->cancel($checkout->shopify_order_id, $note, refund: $refund);

            $checkout->forceFill([
                'status' => CheckoutStatus::Cancelled,
                'cancelled_at' => now(),
                'refunded_at' => $refund ? now() : null,
                'cashier_id' => $cashier->id,
            ])->save();
        });
    }

    private function alreadyHandled(KioskCheckout $checkout): StaffActionRefused
    {
        $what = match (true) {
            $checkout->cancelled_at !== null => 'was already cancelled',
            $checkout->kitchen_status !== null => 'is already in the kitchen',
            default => 'was already handled',
        };

        return new StaffActionRefused('already_handled', "Order {$checkout->shopify_order_name} {$what}.");
    }

    /**
     * @param  callable(KioskCheckout): void  $action
     */
    private function settle(KioskCheckout $checkout, callable $action): KioskCheckout
    {
        return Cache::lock("kiosk-staff:{$checkout->id}", 30)->block(15, function () use ($checkout, $action): KioskCheckout {
            $checkout->refresh();

            try {
                $action($checkout);
            } catch (ShopifyException $exception) {
                Log::error('Kiosk cashier action failed on Shopify', [
                    'checkout' => $checkout->uuid,
                    'error' => $exception->getMessage(),
                    'details' => $exception->details,
                ]);

                throw StaffActionRefused::shopifyFailed();
            }

            return $checkout;
        });
    }
}
