<?php

namespace App\Services\Shopify;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Shopify Storefront GraphQL client, server-side only. The token never reaches the
 * browser or the theme.
 *
 * Used to let Shopify price a cart exactly as the online store would: discount codes,
 * automatic discounts and app (Function) discounts.
 *
 * Token, in this order:
 * 1. SHOPIFY_STOREFRONT_PRIVATE_TOKEN from .env (Headless channel), if set;
 * 2. otherwise the kiosk app makes its own Storefront token once through the Admin API
 *    (storefrontAccessTokenCreate) and keeps it. That needs the app scopes
 *    unauthenticated_read_product_listings, unauthenticated_read_checkouts and
 *    unauthenticated_write_checkouts; without them coupons are simply off.
 */
class ShopifyStorefront
{
    private const TOKEN_CACHE_KEY = 'shopify:storefront-app-token';

    private const NO_TOKEN = 'none';

    private const TOKEN_TITLE = 'Kiosk checkout';

    private const TOKENS_QUERY = <<<'GRAPHQL'
        query KioskStorefrontTokens {
          shop { storefrontAccessTokens(first: 100) { nodes { accessToken title } } }
        }
        GRAPHQL;

    private const TOKEN_CREATE = <<<'GRAPHQL'
        mutation KioskStorefrontTokenCreate($input: StorefrontAccessTokenInput!) {
          storefrontAccessTokenCreate(input: $input) {
            storefrontAccessToken { accessToken }
            userErrors { field message }
          }
        }
        GRAPHQL;

    public function __construct(private readonly ShopifyAdmin $admin) {}

    public function isConfigured(): bool
    {
        return $this->credentials() !== null;
    }

    /**
     * Sends one request; a network error or a 5xx/429 is tried once more (the mutations
     * used here only create throwaway carts, so a repeat is harmless).
     *
     * @param  array<string, mixed>  $variables
     * @return array<string, mixed> the "data" object
     */
    public function send(string $document, array $variables = [], ?string $buyerIp = null): array
    {
        $credentials = $this->credentials();
        if ($credentials === null) {
            throw new ShopifyException('No Shopify Storefront token (see ShopifyStorefront).');
        }

        [$isPrivate, $token] = $credentials;
        $headers = $isPrivate
            ? ['Shopify-Storefront-Private-Token' => $token]
            : ['X-Shopify-Storefront-Access-Token' => $token];
        if ($isPrivate && $buyerIp !== null && filter_var($buyerIp, FILTER_VALIDATE_IP)) {
            $headers['Shopify-Storefront-Buyer-IP'] = $buyerIp;
        }

        for ($attempt = 1; ; $attempt++) {
            try {
                $response = Http::withHeaders($headers)
                    ->acceptJson()
                    ->asJson()
                    ->connectTimeout(5)
                    ->timeout(15)
                    ->post($this->endpoint(), ['query' => $document, 'variables' => (object) $variables]);
            } catch (ConnectionException $exception) {
                if ($attempt < 2) {
                    continue;
                }

                throw new ShopifyException('Could not reach the Shopify Storefront API: '.$exception->getMessage(), retryable: true);
            }

            if (($response->serverError() || $response->status() === 429) && $attempt < 2) {
                usleep(300_000);

                continue;
            }

            if (! $isPrivate && in_array($response->status(), [401, 403], true)) {
                // The app's token was deleted in Shopify: make a new one next time.
                Cache::forget(self::TOKEN_CACHE_KEY);
            }

            if ($response->failed()) {
                throw new ShopifyException(
                    "Shopify Storefront API refused the request (HTTP {$response->status()}).",
                    retryable: $response->serverError() || $response->status() === 429,
                    details: (array) $response->json(),
                );
            }

            $errors = $response->json('errors');
            if (! empty($errors)) {
                throw new ShopifyException('Shopify Storefront GraphQL error.', details: (array) $errors);
            }

            return $response->json('data') ?? [];
        }
    }

    /**
     * @return array{0: bool, 1: string}|null [is private token, token]
     */
    private function credentials(): ?array
    {
        $private = (string) config('services.shopify.storefront_private_token');
        if ($private !== '') {
            return [true, $private];
        }

        $token = $this->appToken();

        return $token === null ? null : [false, $token];
    }

    /**
     * The app's own Storefront token: reused if Shopify already has one with our title,
     * else created. A failure is remembered for 10 minutes so a missing scope doesn't
     * cost an Admin call on every quote.
     */
    private function appToken(): ?string
    {
        $cached = Cache::get(self::TOKEN_CACHE_KEY);
        if (is_string($cached)) {
            return $cached === self::NO_TOKEN ? null : $cached;
        }

        return Cache::lock(self::TOKEN_CACHE_KEY.':lock', 15)->block(10, function (): ?string {
            $cached = Cache::get(self::TOKEN_CACHE_KEY);
            if (is_string($cached)) {
                return $cached === self::NO_TOKEN ? null : $cached;
            }

            try {
                $token = $this->findOrCreateAppToken();
            } catch (ShopifyException $exception) {
                Log::warning('Kiosk coupons are off: no Storefront token. Add the app scopes unauthenticated_read_product_listings, unauthenticated_read_checkouts, unauthenticated_write_checkouts (or set SHOPIFY_STOREFRONT_PRIVATE_TOKEN).', [
                    'error' => $exception->getMessage(),
                    'details' => $exception->details,
                ]);
                Cache::put(self::TOKEN_CACHE_KEY, self::NO_TOKEN, now()->addMinutes(10));

                return null;
            }

            Cache::forever(self::TOKEN_CACHE_KEY, $token);

            return $token;
        });
    }

    /**
     * @throws ShopifyException
     */
    private function findOrCreateAppToken(): string
    {
        $existing = collect(data_get($this->admin->query(self::TOKENS_QUERY), 'shop.storefrontAccessTokens.nodes', []))
            ->firstWhere('title', self::TOKEN_TITLE);
        if (is_array($existing) && ! empty($existing['accessToken'])) {
            return (string) $existing['accessToken'];
        }

        $data = $this->admin->mutate(self::TOKEN_CREATE, ['input' => ['title' => self::TOKEN_TITLE]]);
        $token = data_get($data, 'storefrontAccessTokenCreate.storefrontAccessToken.accessToken');
        if (! is_string($token) || $token === '') {
            throw new ShopifyException('Shopify did not create a Storefront token.', details: (array) data_get($data, 'storefrontAccessTokenCreate.userErrors', []));
        }

        return $token;
    }

    private function endpoint(): string
    {
        return sprintf(
            'https://%s/api/%s/graphql.json',
            config('services.shopify.shop_domain'),
            config('services.shopify.api_version'),
        );
    }
}
