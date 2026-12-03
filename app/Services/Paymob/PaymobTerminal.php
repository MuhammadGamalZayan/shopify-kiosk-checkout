<?php

namespace App\Services\Paymob;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Paymob Accept card-machine (POS terminal) payments — the same three calls the
 * old kiosk page made from the browser, now server-side with the key in .env:
 *  1. POST /api/auth/tokens                           → auth token
 *  2. POST /api/ecommerce/orders (send_pay_notification_to_terminal_id)
 *                                                      → the amount appears on the machine
 *  3. POST /api/ecommerce/orders/transaction_inquiry  → paid / declined / still waiting
 */
class PaymobTerminal
{
    private const TOKEN_CACHE_KEY = 'paymob:auth-token';

    /**
     * Sends the amount to the card machine. Returns Paymob's order id.
     *
     * @param  string  $merchantOrderId  our checkout uuid (unique per Paymob order)
     */
    public function requestPayment(string $terminalId, int $amount, string $currency, string $merchantOrderId): string
    {
        $response = $this->post('/api/ecommerce/orders', [
            'auth_token' => $this->authToken(),
            'delivery_needed' => 'false',
            'amount_cents' => (string) $amount,
            'currency' => $currency,
            'merchant_order_id' => $merchantOrderId,
            'items' => [],
            'send_pay_notification_to_terminal_id' => is_numeric($terminalId) ? (int) $terminalId : $terminalId,
            'preferred_payment_method' => 'card',
        ]);

        $orderId = $response->json('id');
        if ($response->failed() || $orderId === null) {
            throw new PaymobException("Paymob did not create the terminal order (HTTP {$response->status()}).".$this->describe($response));
        }

        return (string) $orderId;
    }

    /**
     * Asks Paymob what happened to the payment for one of its orders.
     * Same reading as the old page: PAID → paid; UNPAID / REJECTED / DECLINED → failed;
     * anything else (no transaction yet, an error) → still waiting.
     */
    public function check(string $paymobOrderId): TerminalPayment
    {
        $response = $this->post('/api/ecommerce/orders/transaction_inquiry', [
            'auth_token' => $this->authToken(),
            'order_id' => is_numeric($paymobOrderId) ? (int) $paymobOrderId : $paymobOrderId,
        ]);

        if ($response->status() === 401) {
            Cache::forget(self::TOKEN_CACHE_KEY);
        }

        $json = (array) $response->json();
        $status = strtoupper((string) (data_get($json, 'order.payment_status') ?? data_get($json, 'payment_status') ?? ''));

        $state = match (true) {
            $status === 'PAID' => TerminalPayment::PAID,
            in_array($status, ['UNPAID', 'REJECTED', 'DECLINED'], true) => TerminalPayment::FAILED,
            default => TerminalPayment::WAITING,
        };

        $amount = data_get($json, 'amount_cents') ?? data_get($json, 'order.amount_cents');

        return new TerminalPayment(
            state: $state,
            transactionId: isset($json['id']) ? (string) $json['id'] : null,
            amount: is_numeric($amount) ? (int) $amount : null,
            currency: data_get($json, 'currency') ?? data_get($json, 'order.currency'),
            responseCode: $this->firstString($json, ['txn_response_code', 'order.txn_response_code', 'data.txn_response_code', 'data.0.txn_response_code']),
            gatewayMessage: $this->firstString($json, ['data.message', 'message', 'order.message']),
        );
    }

    private function authToken(): string
    {
        $cached = Cache::get(self::TOKEN_CACHE_KEY);
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        $apiKey = (string) config('services.paymob.api_key');
        if ($apiKey === '') {
            throw new PaymobException('Paymob API key is not configured.');
        }

        $response = $this->post('/api/auth/tokens', ['api_key' => $apiKey]);
        $token = (string) $response->json('token', '');

        if ($response->failed() || $token === '') {
            throw new PaymobException("Paymob refused the API key (HTTP {$response->status()}).".$this->describe($response));
        }

        // Paymob auth tokens last about an hour.
        Cache::put(self::TOKEN_CACHE_KEY, $token, now()->addMinutes(50));

        return $token;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function post(string $path, array $payload): Response
    {
        try {
            return Http::acceptJson()
                ->asJson()
                ->connectTimeout(5)
                ->timeout(15)
                ->post(rtrim((string) config('services.paymob.base_url'), '/').$path, $payload);
        } catch (ConnectionException $exception) {
            throw new PaymobException('Paymob is unreachable: '.$exception->getMessage(), previous: $exception);
        }
    }

    /**
     * Paymob's own words for a failed call (its "detail"/"message" and, on 429,
     * how long to wait) — for the log, so a refusal can be told apart from a block.
     */
    private function describe(Response $response): string
    {
        $detail = $this->firstString((array) $response->json(), ['detail', 'message', 'error']);
        if ($detail === null) {
            $detail = trim(mb_substr(strip_tags($response->body()), 0, 200));
        }

        $parts = array_filter([
            $detail !== '' ? 'Paymob says: '.$detail : null,
            $response->header('Retry-After') !== '' ? 'Retry-After: '.$response->header('Retry-After') : null,
        ]);

        return $parts === [] ? '' : ' '.implode(' · ', $parts);
    }

    /**
     * @param  array<string, mixed>  $json
     * @param  list<string>  $paths
     */
    private function firstString(array $json, array $paths): ?string
    {
        foreach ($paths as $path) {
            $value = data_get($json, $path);
            if (is_scalar($value) && trim((string) $value) !== '') {
                return trim((string) $value);
            }
        }

        return null;
    }
}
