<?php

namespace App\Http\Controllers\Api\Kiosk;

use App\Http\Controllers\Controller;
use App\Http\Middleware\VerifyShopifyAppProxy;
use App\Http\Requests\StoreKioskCheckoutRequest;
use App\Http\Resources\KioskCheckoutResource;
use App\Models\KioskCheckout;
use App\Services\Checkout\CardPayment;
use App\Services\Checkout\PlaceCheckout;
use App\Support\BuyerIp;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CheckoutController extends Controller
{
    /**
     * POST /apps/kiosk/checkouts — place an order. Repeating the same
     * idempotency key returns the same checkout (200 instead of 201).
     */
    public function store(StoreKioskCheckoutRequest $request, PlaceCheckout $placeCheckout): JsonResponse
    {
        try {
            [$checkout, $created] = $placeCheckout->handle(
                VerifyShopifyAppProxy::kiosk($request),
                $request->validated(),
                BuyerIp::of($request),
            );
        } catch (LockTimeoutException) {
            return response()->json([
                'message' => 'Your order is still being placed. Please wait a moment.',
                'code' => 'in_progress',
            ], 409);
        }

        $checkout->loadMissing('kiosk');

        return KioskCheckoutResource::make($checkout)
            ->response()
            ->setStatusCode($created ? 201 : 200);
    }

    /**
     * GET /apps/kiosk/checkouts/{uuid} — only the kiosk that placed it can read it.
     * Polled every 3 seconds while the customer pays on the card machine; each poll
     * may ask Paymob for the result (throttled in CardPayment).
     */
    public function show(Request $request, KioskCheckout $checkout, CardPayment $cardPayment): KioskCheckoutResource
    {
        abort_unless($checkout->kiosk_id === VerifyShopifyAppProxy::kiosk($request)->id, 404);

        $checkout->loadMissing('kiosk');

        return KioskCheckoutResource::make($cardPayment->refresh($checkout));
    }
}
