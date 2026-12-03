<?php

namespace App\Services\Checkout;

use App\Enums\CheckoutStatus;
use App\Enums\PaymentMethod;
use App\Enums\SmsStatus;
use App\Jobs\SendCheckoutSms;
use App\Models\Kiosk;
use App\Models\KioskCheckout;
use App\Services\Shopify\ShopifyException;
use Illuminate\Support\Facades\Cache;

/**
 * Handles one "Place order" press.
 *
 * Idempotent: the kiosk's idempotency key is locked while the request runs and is
 * unique in the database, so a double tap, a resent request or two tabs all end on
 * the same checkout. Nothing is stored until Shopify has priced the cart.
 */
class PlaceCheckout
{
    public function __construct(
        private readonly CartPricer $pricer,
        private readonly ShopifyOrderCreator $orders,
        private readonly CardPayment $cardPayment,
        private readonly CouponGuard $couponGuard,
    ) {}

    /**
     * @param  array{idempotency_key: string, payment_method: string, customer: array{name: string, phone: string}, lines: list<array<string, mixed>>, expected_total: int, currency: string, discount_code?: string|null}  $data
     * @return array{0: KioskCheckout, 1: bool} the checkout and whether it was created now
     */
    public function handle(Kiosk $kiosk, array $data, ?string $buyerIp = null): array
    {
        $lockKey = "kiosk-checkout:{$kiosk->id}:{$data['idempotency_key']}";

        return Cache::lock($lockKey, 60)->block(25, function () use ($kiosk, $data, $buyerIp): array {
            $existing = KioskCheckout::query()
                ->where('kiosk_id', $kiosk->id)
                ->where('idempotency_key', $data['idempotency_key'])
                ->first();

            if ($existing !== null) {
                return [$existing, false];
            }

            $code = $data['discount_code'] ?? null;
            if ($code === null) {
                return [$this->place($kiosk, $data, null, $buyerIp), true];
            }

            // One coupon use at a time across all kiosks, so its limits hold.
            return Cache::lock('kiosk-coupon:'.$code, 60)->block(20, fn (): array => [$this->place($kiosk, $data, $code, $buyerIp), true]);
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function place(Kiosk $kiosk, array $data, ?string $code, ?string $buyerIp): KioskCheckout
    {
        $priced = $this->pricer->price($data['lines'], $data['expected_total'], $code, $buyerIp);

        if ($code !== null) {
            $this->couponGuard->check($code, $data['customer']['phone']);
        }

        $checkout = new KioskCheckout;
        $checkout->forceFill([
            'kiosk_id' => $kiosk->id,
            'idempotency_key' => $data['idempotency_key'],
            'payment_method' => PaymentMethod::from($data['payment_method']),
            'status' => CheckoutStatus::Processing,
            'customer_name' => $data['customer']['name'],
            'customer_phone' => $data['customer']['phone'],
            'lines' => $priced['lines'],
            'total' => $priced['total'],
            'subtotal' => $priced['subtotal'],
            'discount_total' => $priced['discount_total'],
            'discount_code' => $code,
            'discounts' => $priced['discounts'],
            'currency' => $data['currency'],
            'sms_status' => SmsStatus::Pending,
        ])->save();
        $checkout->setRelation('kiosk', $kiosk);

        if ($checkout->payment_method === PaymentMethod::Card) {
            // Card: the amount goes to this kiosk's machine; the order is created
            // once Paymob confirms the payment (CardPayment::refresh).
            $this->cardPayment->start($checkout);
        } else {
            // Cash: the order is created now, as pending, for the cashier.
            $this->createCashOrder($checkout);
        }

        return $checkout;
    }

    private function createCashOrder(KioskCheckout $checkout): void
    {
        try {
            $this->orders->create($checkout);
        } catch (ShopifyException) {
            $checkout->forceFill([
                'status' => CheckoutStatus::Failed,
                'error_code' => 'order_failed',
                'error_message' => 'We couldn’t place your order right now. Nothing was charged. Please try again or ask a member of staff.',
                'sms_status' => SmsStatus::Skipped,
            ])->save();

            return;
        }

        SendCheckoutSms::dispatchAfterResponse($checkout->id);
    }
}
