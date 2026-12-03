<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * A cashier or kitchen action that can't be done, with a message for the screen:
 * the order was already handled (409) or Shopify didn't accept the change (502).
 */
class StaffActionRefused extends RuntimeException
{
    public function __construct(
        public readonly string $problemCode,
        string $message,
        public readonly int $status = 409,
    ) {
        parent::__construct($message);
    }

    public static function shopifyFailed(): self
    {
        return new self('shopify_failed', 'Shopify didn’t accept the change. Please try again.', 502);
    }

    public function render(): JsonResponse
    {
        return response()->json(['message' => $this->getMessage(), 'code' => $this->problemCode], $this->status);
    }
}
