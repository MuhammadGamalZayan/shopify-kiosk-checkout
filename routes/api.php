<?php

use App\Http\Controllers\Api\Kiosk\CheckoutController;
use App\Http\Controllers\Api\Kiosk\KioskSessionController;
use App\Http\Middleware\VerifyShopifyAppProxy;
use Illuminate\Support\Facades\Route;

/*
| Kiosk API — reachable only through the Shopify App Proxy.
| App proxy URL in the Shopify app: https://<this host>/api/kiosk/v1
| so the storefront's /apps/kiosk/session arrives here as /api/kiosk/v1/session.
*/
Route::prefix('kiosk/v1')
    ->name('kiosk.')
    ->middleware([VerifyShopifyAppProxy::class, 'throttle:kiosk'])
    ->group(function (): void {
        Route::get('session', KioskSessionController::class)->name('session');

        Route::post('checkouts', [CheckoutController::class, 'store'])
            ->middleware('throttle:kiosk-checkouts')
            ->name('checkouts.store');

        Route::get('checkouts/{checkout}', [CheckoutController::class, 'show'])
            ->whereUuid('checkout')
            ->name('checkouts.show');
    });
