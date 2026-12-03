<?php

use App\Http\Controllers\Api\Kiosk\CheckoutController;
use App\Http\Controllers\Api\Kiosk\KioskSessionController;
use App\Http\Controllers\Api\Kiosk\QuoteController;
use App\Http\Controllers\Api\Staff\CashierOrderController;
use App\Http\Controllers\Api\Staff\KitchenOrderController;
use App\Http\Middleware\EnsureKioskRole;
use App\Http\Middleware\VerifyShopifyAppProxy;
use Illuminate\Support\Facades\Route;

/*
| Kiosk API — reachable only through the Shopify App Proxy.
| App proxy URL in the Shopify app: https://<this host>/api/kiosk/v1
| so the storefront's /apps/kiosk/session arrives here as /api/kiosk/v1/session.
|
| Every signed-in account has one role (kiosks.role): kiosk screens place orders,
| the cashier settles cash orders, the kitchen runs the board — each only its own.
*/
Route::prefix('kiosk/v1')
    ->name('kiosk.')
    ->middleware([VerifyShopifyAppProxy::class, 'throttle:kiosk'])
    ->group(function (): void {
        Route::get('session', KioskSessionController::class)->name('session');

        Route::middleware(EnsureKioskRole::class.':kiosk')->group(function (): void {
            Route::post('checkouts/quote', QuoteController::class)->name('checkouts.quote');

            Route::post('checkouts', [CheckoutController::class, 'store'])
                ->middleware('throttle:kiosk-checkouts')
                ->name('checkouts.store');

            Route::get('checkouts/{checkout}', [CheckoutController::class, 'show'])
                ->whereUuid('checkout')
                ->name('checkouts.show');
        });

        Route::middleware(EnsureKioskRole::class.':cashier')
            ->prefix('cashier/orders')
            ->name('cashier.orders.')
            ->group(function (): void {
                Route::get('/', [CashierOrderController::class, 'index'])->name('index');
                Route::post('{checkout}/paid', [CashierOrderController::class, 'paid'])->whereUuid('checkout')->name('paid');
                Route::post('{checkout}/return', [CashierOrderController::class, 'return'])->whereUuid('checkout')->name('return');
                Route::post('{checkout}/cancel', [CashierOrderController::class, 'cancel'])->whereUuid('checkout')->name('cancel');
            });

        Route::get('cashier/history', [CashierOrderController::class, 'history'])
            ->middleware(EnsureKioskRole::class.':cashier')
            ->name('cashier.history');

        Route::middleware(EnsureKioskRole::class.':kitchen')
            ->prefix('kitchen/orders')
            ->name('kitchen.orders.')
            ->group(function (): void {
                Route::get('/', [KitchenOrderController::class, 'index'])->name('index');
                Route::post('{checkout}/status', [KitchenOrderController::class, 'update'])->whereUuid('checkout')->name('status');
                Route::post('{checkout}/send-to-cashier', [KitchenOrderController::class, 'sendToCashier'])->whereUuid('checkout')->name('send-to-cashier');
            });
    });
