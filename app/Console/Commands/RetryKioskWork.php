<?php

namespace App\Console\Commands;

use App\Enums\CheckoutStatus;
use App\Enums\SmsStatus;
use App\Jobs\SendCheckoutSms;
use App\Models\KioskCheckout;
use App\Services\Checkout\CardPayment;
use App\Services\Checkout\ShopifyOrderCreator;
use App\Services\Shopify\ShopifyException;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Runs every minute from the scheduler (shared hosting: no queue worker).
 *  - Card payments past their window: ask Paymob again for up to 15 minutes.
 *  - Card checkouts that are paid but have no Shopify order yet: create it.
 *  - Orders whose SMS failed or never went out: send it again.
 */
#[Signature('kiosk:retry')]
#[Description('Retry Shopify orders for paid card checkouts and failed order SMS')]
class RetryKioskWork extends Command
{
    public function handle(ShopifyOrderCreator $orders, CardPayment $cardPayment): int
    {
        $retries = config('kiosk.retries');

        // Card payments whose page was closed, or that timed out on the page: keep asking
        // Paymob for a while, so money taken late still becomes an order.
        KioskCheckout::query()
            ->with('kiosk')
            ->whereIn('status', [CheckoutStatus::AwaitingPayment, CheckoutStatus::Expired])
            ->whereNotNull('paymob_order_id')
            ->where('payment_expires_at', '<', now())
            ->where('payment_expires_at', '>', now()->subMinutes((int) config('kiosk.card.late_check_minutes')))
            ->limit(20)
            ->get()
            ->each(fn (KioskCheckout $checkout) => $cardPayment->refresh($checkout, late: true));

        KioskCheckout::query()
            ->with('kiosk')
            ->where('status', CheckoutStatus::Paid)
            ->whereNull('shopify_order_id')
            ->where('order_attempts', '<', $retries['order_max_attempts'])
            ->where('updated_at', '<', now()->subMinute())
            ->limit(20)
            ->get()
            ->each(function (KioskCheckout $checkout) use ($orders): void {
                try {
                    $orders->create($checkout);
                    SendCheckoutSms::dispatchSync($checkout->id);
                    $this->info("Order created for checkout {$checkout->uuid}.");
                } catch (ShopifyException $exception) {
                    $this->warn("Order still failing for checkout {$checkout->uuid}: {$exception->getMessage()}");
                }
            });

        KioskCheckout::query()
            ->whereNotNull('shopify_order_id')
            ->whereIn('sms_status', [SmsStatus::Pending, SmsStatus::Failed])
            ->where('sms_attempts', '<', $retries['sms_max_attempts'])
            ->where('updated_at', '<', now()->subMinute())
            // An "order placed" SMS hours later only confuses the customer.
            ->where('created_at', '>', now()->subMinutes($retries['sms_max_age_minutes']))
            ->limit(50)
            ->pluck('id')
            ->each(fn (int $id) => SendCheckoutSms::dispatchSync($id));

        return self::SUCCESS;
    }
}
