<?php

namespace App\Services\Shopify;

use RuntimeException;

/**
 * Anything that went wrong talking to Shopify.
 * "retryable": a network problem, 5xx or throttling — trying again later may work.
 * Not retryable: Shopify refused the request (bad token, userErrors…).
 */
class ShopifyException extends RuntimeException
{
    /**
     * @param  array<int|string, mixed>  $details
     */
    public function __construct(
        string $message,
        public readonly bool $retryable = false,
        public readonly array $details = [],
    ) {
        parent::__construct($message);
    }
}
