<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;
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

    /**
     * An expected answer, not a crash: one line in the log, no stack trace.
     */
    public function report(): void
    {
        Log::info('Kiosk checkout refused', ['code' => $this->problemCode, 'message' => $this->getMessage()]);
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
