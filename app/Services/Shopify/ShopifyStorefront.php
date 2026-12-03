<?php

namespace App\Services\Shopify;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Shopify Storefront GraphQL client, server-side only, with the private access token
 * (SHOPIFY_STOREFRONT_PRIVATE_TOKEN). The token never reaches the browser or the theme.
 *
 * Used to let Shopify price a cart exactly as the online store would: discount codes,
 * automatic discounts and app (Function) discounts.
 */
class ShopifyStorefront
{
    public function isConfigured(): bool
    {
        return (string) config('services.shopify.storefront_private_token') !== '';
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
        if (! $this->isConfigured()) {
            throw new ShopifyException('The Shopify Storefront token is not configured.');
        }

        $headers = ['Shopify-Storefront-Private-Token' => (string) config('services.shopify.storefront_private_token')];
        if ($buyerIp !== null && filter_var($buyerIp, FILTER_VALIDATE_IP)) {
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

    private function endpoint(): string
    {
        return sprintf(
            'https://%s/api/%s/graphql.json',
            config('services.shopify.shop_domain'),
            config('services.shopify.api_version'),
        );
    }
}
