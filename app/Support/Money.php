<?php

namespace App\Support;

use InvalidArgumentException;

/**
 * Money is kept as integer piastres everywhere (485.00 EGP = 48500).
 * Conversions are done on strings so no float rounding can creep in.
 */
final class Money
{
    /**
     * "100", "100.5", "100.50" → 10050
     */
    public static function fromDecimal(string $amount): int
    {
        if (! preg_match('/^(\d+)(?:\.(\d{1,2}))?$/', trim($amount), $parts)) {
            throw new InvalidArgumentException("Invalid money amount [{$amount}].");
        }

        return (int) $parts[1] * 100 + (int) str_pad($parts[2] ?? '0', 2, '0');
    }

    /**
     * 10050 → "100.50" (the format Shopify's Decimal inputs expect).
     */
    public static function toDecimal(int $minor): string
    {
        return intdiv($minor, 100).'.'.str_pad((string) ($minor % 100), 2, '0', STR_PAD_LEFT);
    }

    /**
     * 48500 → "485 EGP", 5956 → "59.56 EGP".
     */
    public static function format(int $minor, string $currency = 'EGP'): string
    {
        $decimals = $minor % 100 === 0 ? 0 : 2;

        return number_format($minor / 100, $decimals).' '.$currency;
    }
}
