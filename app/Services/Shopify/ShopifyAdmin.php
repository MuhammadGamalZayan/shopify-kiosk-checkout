<?php

namespace App\Services\Shopify;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Shopify Admin GraphQL client for the kiosk app.
 *
 * Access token: SHOPIFY_ADMIN_ACCESS_TOKEN when set (offline token), otherwise a
 * 24-hour token from the client credentials grant, cached until shortly before it
 * expires. Secrets come from config only and are never logged.
 */
class ShopifyAdmin
{
    private const TOKEN_CACHE_KEY = 'shopify:admin-access-token';

    /**
     * Read-only query: safe to retry on network errors.
     *
     * @param  array<string, mixed>  $variables
     * @return array<string, mixed> the "data" object
     */
    public function query(string $query, array $variables = []): array
    {
        return $this->send($query, $variables, retries: 2);
    }

    /**
     * Mutation: never retried automatically, because a timeout may still have
     * created the order. Callers decide (and check sourceIdentifier) instead.
     *
     * @param  array<string, mixed>  $variables
     * @return array<string, mixed> the "data" object
     */
    public function mutate(string $mutation, array $variables = []): array
    {
        return $this->send($mutation, $variables, retries: 0);
    }

    /**
     * @param  array<string, mixed>  $variables
     * @return array<string, mixed>
     */
    private function send(string $document, array $variables, int $retries): array
    {
        $attempt = 0;

        while (true) {
            $attempt++;

            try {
                $response = Http::withHeaders(['X-Shopify-Access-Token' => $this->accessToken()])
                    ->acceptJson()
                    ->asJson()
                    ->connectTimeout(5)
                    ->timeout(20)
                    ->post($this->endpoint(), ['query' => $document, 'variables' => (object) $variables]);
            } catch (ConnectionException $exception) {
                $error = new ShopifyException('Could not reach Shopify: '.$exception->getMessage(), retryable: true);
            }

            if (isset($response)) {
                if ($response->status() === 401) {
                    Cache::forget(self::TOKEN_CACHE_KEY);
                }

                $error = $this->errorFrom($response);
                if ($error === null) {
                    return $response->json('data') ?? [];
                }
            }

            if (! $error->retryable || $attempt > $retries) {
                throw $error;
            }

            unset($response);
            usleep(400_000 * $attempt);
        }
    }

    private function errorFrom(Response $response): ?ShopifyException
    {
        if ($response->serverError() || $response->status() === 429) {
            return new ShopifyException("Shopify returned HTTP {$response->status()}.", retryable: true);
        }

        if ($response->failed()) {
            return new ShopifyException("Shopify refused the request (HTTP {$response->status()}).", details: (array) $response->json());
        }

        $errors = $response->json('errors');
        if (! empty($errors)) {
            $throttled = collect($errors)->contains(fn ($error) => data_get($error, 'extensions.code') === 'THROTTLED');

            return new ShopifyException('Shopify GraphQL error.', retryable: $throttled, details: (array) $errors);
        }

        return null;
    }

    private function endpoint(): string
    {
        return sprintf(
            'https://%s/admin/api/%s/graphql.json',
            config('services.shopify.shop_domain'),
            config('services.shopify.api_version'),
        );
    }

    private function accessToken(): string
    {
        $offlineToken = (string) config('services.shopify.admin_access_token');
        if ($offlineToken !== '') {
            return $offlineToken;
        }

        $cached = Cache::get(self::TOKEN_CACHE_KEY);
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        return Cache::lock(self::TOKEN_CACHE_KEY.':lock', 15)->block(10, function (): string {
            $cached = Cache::get(self::TOKEN_CACHE_KEY);
            if (is_string($cached) && $cached !== '') {
                return $cached;
            }

            [$token, $expiresIn] = $this->requestClientCredentialsToken();
            Cache::put(self::TOKEN_CACHE_KEY, $token, max(60, $expiresIn - 600));

            return $token;
        });
    }

    /**
     * @return array{0: string, 1: int}
     */
    private function requestClientCredentialsToken(): array
    {
        $clientId = (string) config('services.shopify.client_id');
        $clientSecret = (string) config('services.shopify.client_secret');

        if ($clientId === '' || $clientSecret === '') {
            throw new ShopifyException('Shopify app credentials are not configured.');
        }

        try {
            $response = Http::asForm()
                ->acceptJson()
                ->connectTimeout(5)
                ->timeout(15)
                ->post(sprintf('https://%s/admin/oauth/access_token', config('services.shopify.shop_domain')), [
                    'grant_type' => 'client_credentials',
                    'client_id' => $clientId,
                    'client_secret' => $clientSecret,
                ]);
        } catch (ConnectionException $exception) {
            throw new ShopifyException('Could not reach Shopify for a token.', retryable: true);
        }

        $token = (string) $response->json('access_token', '');
        if ($response->failed() || $token === '') {
            throw new ShopifyException(
                "Shopify did not issue an access token (HTTP {$response->status()}).",
                retryable: $response->serverError(),
                details: ['error' => $response->json('error')],
            );
        }

        return [$token, (int) $response->json('expires_in', 86399)];
    }
}
