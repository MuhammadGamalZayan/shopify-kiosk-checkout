<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * The cart can't be ordered as it is (price changed, sold out, removed item).
 * Rendered as 409 with a message for the customer and one per affected line;
 * the kiosk page shows it and reloads the cart.
 */
class CheckoutProblem extends RuntimeException
{
    /**
     * @param  list<array{variant_id: int, message: string}>  $lines
     */
    public function __construct(
        public readonly string $problemCode,
        string $message,
        public readonly array $lines = [],
    ) {
        parent::__construct($message);
    }

    public function render(): JsonResponse
    {
        return response()->json([
            'message' => $this->getMessage(),
            'code' => $this->problemCode,
            'lines' => $this->lines,
        ], 409);
    }
}
