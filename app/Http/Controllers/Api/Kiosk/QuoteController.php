<?php

namespace App\Http\Controllers\Api\Kiosk;

use App\Http\Controllers\Controller;
use App\Http\Middleware\VerifyShopifyAppProxy;
use App\Http\Requests\QuoteKioskCartRequest;
use App\Services\Checkout\CartPricer;
use App\Support\BuyerIp;
use App\Support\Money;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\RateLimiter;

class QuoteController extends Controller
{
    /**
     * POST /apps/kiosk/checkouts/quote — the cart's prices as Shopify sees them: each line
     * before and after discounts, the discounts (coupon, automatic, app) and the total.
     * The page shows these numbers and sends the total back as expected_total.
     *
     * A coupon that can't be used is not an error: coupon.applied is false with the reason.
     * Each such try counts; too many in a minute and the kiosk has to wait (no guessing).
     */
    public function __invoke(QuoteKioskCartRequest $request, CartPricer $pricer): JsonResponse
    {
        $kiosk = VerifyShopifyAppProxy::kiosk($request);
        $code = $request->validated('discount_code');
        $triesKey = 'kiosk-coupon-tries:'.$kiosk->id;
        $maxTries = (int) config('kiosk.discounts.failed_tries_per_minute');

        if ($code !== null && RateLimiter::tooManyAttempts($triesKey, $maxTries)) {
            return response()->json([
                'message' => 'Too many coupon tries. Please wait a minute and try again.',
                'code' => 'too_many_coupon_tries',
                'retry_after' => RateLimiter::availableIn($triesKey),
            ], 429);
        }

        $quote = $pricer->quote($request->validated('lines'), $code, BuyerIp::of($request));

        if ($quote['coupon'] !== null && ! $quote['coupon']['applied']) {
            RateLimiter::hit($triesKey, 60);
        }

        $currency = (string) config('kiosk.currency');
        $money = fn (int $amount): array => ['amount' => $amount, 'formatted' => Money::format($amount, $currency)];

        return response()->json(['data' => [
            'lines' => array_map(fn (array $line): array => [
                'variant_id' => $line['variant_id'],
                'quantity' => $line['quantity'],
                'unit_price' => $money($line['unit_price']),
                'line_total' => $money($line['line_total']),
                'discount' => $money($line['discount']),
                'final_total' => $money($line['line_total'] - $line['discount']),
                'discounts' => array_map(fn (array $d): array => ['label' => $d['label'], 'amount' => $money($d['amount'])], $line['discounts']),
            ], $quote['lines']),
            'subtotal' => $money($quote['subtotal']),
            'discounts' => array_map(fn (array $d): array => ['label' => $d['label'], 'code' => $d['code'], 'amount' => $money($d['amount'])], $quote['discounts']),
            'discount_total' => $money($quote['discount_total']),
            'total' => $money($quote['total']),
            'coupon' => $quote['coupon'],
        ]]);
    }
}
