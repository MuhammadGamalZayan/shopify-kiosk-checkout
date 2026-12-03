<?php

namespace App\Http\Controllers\Api\Kiosk;

use App\Http\Controllers\Controller;
use App\Http\Middleware\VerifyShopifyAppProxy;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET /apps/kiosk/session — proves the whole chain works (Shopify login →
 * App Proxy signature → kiosk lookup) and tells the page which kiosk it is.
 */
class KioskSessionController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $kiosk = VerifyShopifyAppProxy::kiosk($request);

        return response()->json([
            'data' => [
                'kiosk' => $kiosk->name,
                'role' => $kiosk->role->value,
                'branch' => $kiosk->branch,
                'card_payments' => $kiosk->paymob_terminal_id !== null,
            ],
        ]);
    }
}
