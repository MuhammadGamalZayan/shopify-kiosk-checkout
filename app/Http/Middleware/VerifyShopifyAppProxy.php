<?php

namespace App\Http\Middleware;

use App\Models\Kiosk;
use App\Services\Shopify\AppProxySignature;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * The only way into the kiosk API. A request passes when, in this order:
 *  1. Shopify's App Proxy signature is valid (HMAC-SHA256 with the app's client secret),
 *  2. it is for our shop,
 *  3. its timestamp is close to the server clock,
 *  4. Shopify says a customer is signed in, and that customer is an active kiosk.
 *
 * Anyone who only knows the URL fails at step 1: the browser never sees a signature
 * and the secret never leaves .env. The matched kiosk is attached to the request.
 */
class VerifyShopifyAppProxy
{
    public const KIOSK_ATTRIBUTE = 'kiosk';

    private const LAST_SEEN_EVERY_SECONDS = 300;

    public function __construct(private readonly AppProxySignature $signature) {}

    public function handle(Request $request, Closure $next): Response
    {
        // Counted before anything else so guessing signatures from one address is slow.
        // Proxied traffic comes from Shopify's servers, hence the generous limit.
        $ipKey = 'kiosk-ip:'.$request->ip();
        if (RateLimiter::tooManyAttempts($ipKey, (int) config('kiosk.rate_limits.per_ip'))) {
            return $this->reject($request, 'ip_rate_limited', 429);
        }
        RateLimiter::hit($ipKey, 60);

        if (! $this->signature->isValid((string) $request->server('QUERY_STRING', ''))) {
            return $this->reject($request, 'invalid_signature', 401);
        }

        $shop = strtolower((string) $request->query('shop', ''));
        if (! hash_equals(strtolower((string) config('services.shopify.shop_domain')), $shop)) {
            return $this->reject($request, 'wrong_shop', 401);
        }

        $timestamp = (string) $request->query('timestamp', '');
        $maxSkew = (int) config('kiosk.proxy.max_clock_skew_seconds');
        if (! ctype_digit($timestamp) || abs(now()->getTimestamp() - (int) $timestamp) > $maxSkew) {
            return $this->reject($request, 'stale_timestamp', 401);
        }

        $customerId = (string) $request->query('logged_in_customer_id', '');
        if ($customerId === '' || ! ctype_digit($customerId)) {
            return $this->reject($request, 'not_signed_in', 403);
        }

        $kiosk = Kiosk::query()->active()->where('shopify_customer_id', $customerId)->first();
        if ($kiosk === null) {
            return $this->reject($request, 'not_a_kiosk', 403);
        }

        $this->markSeen($kiosk);
        $request->attributes->set(self::KIOSK_ATTRIBUTE, $kiosk);

        return $next($request);
    }

    /**
     * The kiosk this middleware attached to the request.
     */
    public static function kiosk(Request $request): Kiosk
    {
        $kiosk = $request->attributes->get(self::KIOSK_ATTRIBUTE);

        abort_unless($kiosk instanceof Kiosk, 403);

        return $kiosk;
    }

    private function markSeen(Kiosk $kiosk): void
    {
        if ($kiosk->last_seen_at === null || $kiosk->last_seen_at->lt(now()->subSeconds(self::LAST_SEEN_EVERY_SECONDS))) {
            $kiosk->forceFill(['last_seen_at' => now()])->saveQuietly();
        }
    }

    /**
     * Generic message to the caller; the real reason goes to the log only.
     */
    private function reject(Request $request, string $reason, int $status): JsonResponse
    {
        Log::warning('Kiosk API request rejected', [
            'reason' => $reason,
            'method' => $request->method(),
            'path' => $request->path(),
            'ip' => $request->ip(),
            'forwarded_for' => $request->header('X-Forwarded-For'),
            'shop' => $request->query('shop'),
            'customer_id' => $request->query('logged_in_customer_id'),
        ]);

        $message = match ($status) {
            403 => 'This account can’t place kiosk orders.',
            429 => 'Too many requests. Please wait a moment and try again.',
            default => 'Unauthorized.',
        };

        return response()->json(['message' => $message], $status);
    }
}
