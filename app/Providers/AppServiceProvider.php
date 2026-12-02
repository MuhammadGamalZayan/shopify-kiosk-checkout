<?php

namespace App\Providers;

use App\Http\Middleware\VerifyShopifyAppProxy;
use App\Services\Shopify\AppProxySignature;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(
            AppProxySignature::class,
            fn (): AppProxySignature => new AppProxySignature((string) config('services.shopify.client_secret')),
        );
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureRateLimiting();
    }

    private function configureRateLimiting(): void
    {
        $tooMany = fn (): JsonResponse => response()->json(
            ['message' => 'Too many requests. Please wait a moment and try again.'],
            429,
        );

        // The per-IP limit runs inside VerifyShopifyAppProxy, before the signature check.
        // These run after it (see bootstrap/app.php priority), per kiosk.
        RateLimiter::for('kiosk', fn (Request $request): Limit => Limit::perMinute(config('kiosk.rate_limits.per_kiosk'))
            ->by('kiosk:'.VerifyShopifyAppProxy::kiosk($request)->id)
            ->response($tooMany));

        RateLimiter::for('kiosk-checkouts', fn (Request $request): Limit => Limit::perMinute(config('kiosk.rate_limits.checkouts_per_kiosk'))
            ->by('kiosk-checkouts:'.VerifyShopifyAppProxy::kiosk($request)->id)
            ->response($tooMany));
    }
}
