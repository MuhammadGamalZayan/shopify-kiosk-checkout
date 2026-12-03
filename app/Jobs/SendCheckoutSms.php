<?php

namespace App\Jobs;

use App\Enums\PaymentMethod;
use App\Enums\SmsStatus;
use App\Models\KioskCheckout;
use App\Services\Sms\CommunityAdsSms;
use App\Support\Money;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Sends the order SMS once. Dispatched after the response (the customer never waits
 * for the gateway); failures are retried by `kiosk:retry` from the scheduler.
 */
class SendCheckoutSms implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly int $checkoutId) {}

    public function handle(CommunityAdsSms $sms): void
    {
        Cache::lock("kiosk-sms:{$this->checkoutId}", 60)->get(function () use ($sms): void {
            $checkout = KioskCheckout::with('kiosk')->find($this->checkoutId);

            if ($checkout === null || $checkout->sms_status === SmsStatus::Sent || ! $checkout->hasShopifyOrder()) {
                return;
            }

            if (! $sms->isEnabled()) {
                $checkout->forceFill(['sms_status' => SmsStatus::Skipped])->save();
                Log::warning('Kiosk SMS skipped: SMS_USERNAME or SMS_PASSWORD is empty in .env', [
                    'order' => $checkout->shopify_order_name,
                ]);

                return;
            }

            $checkout->forceFill(['sms_attempts' => $checkout->sms_attempts + 1])->save();

            try {
                $sms->send($checkout->smsPhone(), self::message($checkout));
            } catch (RuntimeException $exception) {
                $checkout->forceFill(['sms_status' => SmsStatus::Failed])->save();
                Log::warning('Kiosk SMS failed', [
                    'checkout' => $checkout->uuid,
                    'order' => $checkout->shopify_order_name,
                    'attempt' => $checkout->sms_attempts,
                    'error' => $exception->getMessage(),
                ]);

                return;
            }

            $checkout->forceFill(['sms_status' => SmsStatus::Sent, 'sms_sent_at' => now()])->save();
        });
    }

    /**
     * Same wording as the old PHP script (English).
     */
    public static function message(KioskCheckout $checkout): string
    {
        $items = array_map(
            fn (array $line): string => $line['title'].($line['variant_title'] ? " ({$line['variant_title']})" : '').' x'.$line['quantity'],
            $checkout->lines,
        );
        $shown = array_slice($items, 0, 6);
        $itemsText = implode(', ', $shown).(count($items) > 6 ? ' +'.(count($items) - 6).' more' : '');

        return implode("\n", [
            "✔️ Dear {$checkout->customer_name},",
            "Your order {$checkout->shopify_order_name}",
            'Total: '.Money::format($checkout->total, $checkout->currency)
                .($checkout->discount_total > 0 ? ' (you saved '.Money::format($checkout->discount_total, $checkout->currency).')' : ''),
            'Payment Method: '.($checkout->payment_method === PaymentMethod::Card ? 'Card' : 'Cash'),
            "Items: {$itemsText}",
            '➡️ '.config('kiosk.instructions.'.$checkout->payment_method->value),
        ]);
    }
}
