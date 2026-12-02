<?php

namespace App\Services\Paymob;

/**
 * What Paymob says about a card-machine payment.
 */
final class TerminalPayment
{
    public const PAID = 'paid';

    public const FAILED = 'failed';

    /** No transaction yet: the customer hasn't finished on the machine. */
    public const WAITING = 'waiting';

    public function __construct(
        public readonly string $state,
        public readonly ?string $transactionId = null,
        public readonly ?int $amount = null,
        public readonly ?string $currency = null,
        public readonly ?string $responseCode = null,
        public readonly ?string $gatewayMessage = null,
    ) {}

    /**
     * The customer-facing reason for a declined payment (same wording as the old page).
     */
    public function declineReason(): string
    {
        $reasons = [
            '05' => 'Declined by the bank.',
            '14' => 'Invalid card number.',
            '51' => 'Insufficient funds.',
            '54' => 'Expired card.',
            '55' => 'Incorrect PIN. Please re-enter your PIN on the card machine.',
            '57' => 'Transaction not permitted.',
            '91' => 'The bank is unavailable. Please try again later.',
            '96' => 'System error. Please try again.',
        ];

        $code = trim((string) $this->responseCode);

        if (isset($reasons[$code])) {
            return "{$reasons[$code]} (Code {$code})";
        }

        if ($code !== '') {
            return "Payment was declined (Code {$code}). Please try again or pay at the cashier.";
        }

        return 'Payment was declined. Please try again or pay at the cashier.';
    }
}
