<?php

namespace App\Services\Checkout;

use App\Enums\CheckoutStatus;
use App\Enums\SmsStatus;
use App\Jobs\SendCheckoutSms;
use App\Models\KioskCheckout;
use App\Services\Paymob\PaymobException;
use App\Services\Paymob\PaymobTerminal;
use App\Services\Paymob\TerminalPayment;
use App\Services\Shopify\ShopifyException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * The card-machine part of a checkout.
 *
 * start():   sends the amount to this kiosk's machine (status awaiting_payment).
 * refresh(): asks Paymob what happened — called while the page polls, and by the
 *            cron for pages that were closed. Paid → the Shopify order is created
 *            as PAID; if Shopify is down the checkout stays "paid" and the cron
 *            retries, so a payment never ends up without an order.
 */
class CardPayment
{
    public function __construct(
        private readonly PaymobTerminal $paymob,
        private readonly ShopifyOrderCreator $orders,
    ) {}

    public function start(KioskCheckout $checkout): void
    {
        try {
            $paymobOrderId = $this->paymob->requestPayment(
                (string) $checkout->kiosk->paymob_terminal_id,
                $checkout->total,
                $checkout->currency,
                $checkout->uuid,
            );
        } catch (PaymobException $exception) {
            Log::error('Kiosk card machine request failed', ['checkout' => $checkout->uuid, 'error' => $exception->getMessage()]);

            $this->fail($checkout, 'machine_unavailable', 'The card machine isn’t responding. Nothing was charged. Please try again or pay at the cashier.');

            return;
        }

        $checkout->forceFill([
            'status' => CheckoutStatus::AwaitingPayment,
            'paymob_order_id' => $paymobOrderId,
            'payment_expires_at' => now()->addSeconds((int) config('kiosk.card.payment_window_seconds')),
        ])->save();
    }

    /**
     * @param  bool  $late  true from the cron after the payment window: a late payment
     *                      still completes, but nothing else changes the status.
     */
    public function refresh(KioskCheckout $checkout, bool $late = false): KioskCheckout
    {
        $watched = $late
            ? in_array($checkout->status, [CheckoutStatus::AwaitingPayment, CheckoutStatus::Expired], true)
            : $checkout->status === CheckoutStatus::AwaitingPayment;

        if (! $watched || $checkout->paymob_order_id === null) {
            return $checkout;
        }

        // However often pages poll, Paymob is asked at most once every few seconds.
        $throttle = Cache::add("kiosk-card-check:{$checkout->id}", true, (int) config('kiosk.card.check_every_seconds'));
        if (! $throttle && ! $late) {
            return $checkout;
        }

        return Cache::lock("kiosk-card:{$checkout->id}", 30)->get(function () use ($checkout, $late): KioskCheckout {
            $checkout->refresh();

            if (! in_array($checkout->status, [CheckoutStatus::AwaitingPayment, CheckoutStatus::Expired], true)) {
                return $checkout;
            }

            try {
                $payment = $this->paymob->check((string) $checkout->paymob_order_id);
            } catch (PaymobException $exception) {
                Log::warning('Kiosk card payment check failed', ['checkout' => $checkout->uuid, 'error' => $exception->getMessage()]);
                $payment = new TerminalPayment(TerminalPayment::WAITING);
            }

            return match ($payment->state) {
                TerminalPayment::PAID => $this->paid($checkout, $payment, $late),
                TerminalPayment::FAILED => $late ? $checkout : $this->declined($checkout, $payment),
                default => $this->stillWaiting($checkout),
            };
        }) ?: $checkout;
    }

    private function paid(KioskCheckout $checkout, TerminalPayment $payment, bool $late): KioskCheckout
    {
        $amountMatches = ($payment->amount === null || $payment->amount === $checkout->total)
            && ($payment->currency === null || strtoupper($payment->currency) === $checkout->currency);

        if (! $amountMatches) {
            Log::critical('Kiosk card payment amount does not match the order', [
                'checkout' => $checkout->uuid,
                'paymob_order' => $checkout->paymob_order_id,
                'expected' => $checkout->total,
                'paid' => $payment->amount,
                'currency' => $payment->currency,
            ]);

            return $this->fail($checkout, 'amount_mismatch', 'Your payment needs to be checked by a member of staff. Please show this screen at the cashier.');
        }

        if ($late || $checkout->status === CheckoutStatus::Expired) {
            Log::warning('Kiosk card payment arrived after the payment window', ['checkout' => $checkout->uuid]);
        }

        $checkout->forceFill([
            'status' => CheckoutStatus::Paid,
            'paid_at' => now(),
            'paymob_transaction_id' => $payment->transactionId,
            'error_code' => null,
            'error_message' => null,
            'sms_status' => SmsStatus::Pending,
        ])->save();

        try {
            $this->orders->create($checkout);
        } catch (ShopifyException) {
            // Paid but no order yet: stays "paid"; kiosk:retry creates it. The page
            // already treats "paid" as success.
            return $checkout;
        }

        SendCheckoutSms::dispatchAfterResponse($checkout->id);

        return $checkout;
    }

    private function declined(KioskCheckout $checkout, TerminalPayment $payment): KioskCheckout
    {
        Log::info('Kiosk card payment declined', [
            'checkout' => $checkout->uuid,
            'code' => $payment->responseCode,
            'gateway_message' => $payment->gatewayMessage,
        ]);

        return $this->fail($checkout, 'card_declined', $payment->declineReason());
    }

    private function stillWaiting(KioskCheckout $checkout): KioskCheckout
    {
        if ($checkout->status === CheckoutStatus::AwaitingPayment && $checkout->payment_expires_at?->isPast()) {
            $checkout->forceFill([
                'status' => CheckoutStatus::Expired,
                'error_code' => 'payment_timeout',
                'error_message' => 'No confirmation was received from the card machine. You can try again or pay at the cashier.',
                'sms_status' => SmsStatus::Skipped,
            ])->save();
        }

        return $checkout;
    }

    private function fail(KioskCheckout $checkout, string $code, string $message): KioskCheckout
    {
        $checkout->forceFill([
            'status' => CheckoutStatus::Failed,
            'error_code' => $code,
            'error_message' => $message,
            'sms_status' => SmsStatus::Skipped,
        ])->save();

        return $checkout;
    }
}
