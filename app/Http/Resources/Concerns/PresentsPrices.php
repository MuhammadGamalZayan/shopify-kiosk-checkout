<?php

namespace App\Http\Resources\Concerns;

use App\Models\KioskCheckout;
use App\Support\Money;

/**
 * Line prices and discounts, shared by the kiosk and the staff resources.
 * Orders placed before discounts existed simply show no discount.
 *
 * @mixin KioskCheckout
 */
trait PresentsPrices
{
    /**
     * @param  array<string, mixed>  $line
     * @return array<string, mixed>
     */
    protected function linePrices(array $line): array
    {
        $discount = (int) ($line['discount'] ?? 0);

        return [
            // Properties starting with "_" are hidden ones (Shopify's convention, used by apps).
            'options' => array_values(array_filter(
                $line['properties'] ?? [],
                fn ($value, $name): bool => ! str_starts_with((string) $name, '_'),
                ARRAY_FILTER_USE_BOTH,
            )),
            'line_total' => $this->money($line['line_total']),
            'discount' => $this->money($discount),
            'final_total' => $this->money($line['line_total'] - $discount),
            'discounts' => array_map(
                fn (array $d): array => ['label' => $d['label'], 'amount' => $this->money($d['amount'])],
                $line['discounts'] ?? [],
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function orderPrices(): array
    {
        return [
            'subtotal' => $this->money($this->subtotal ?? $this->total),
            'discounts' => array_map(
                fn (array $d): array => ['label' => $d['label'], 'code' => $d['code'] ?? null, 'amount' => $this->money($d['amount'])],
                $this->discounts ?? [],
            ),
            'discount_total' => $this->money($this->discount_total ?? 0),
            'discount_code' => $this->discount_code,
            'total' => $this->money($this->total),
        ];
    }

    /**
     * @return array{amount: int, formatted: string}
     */
    protected function money(int $amount): array
    {
        return ['amount' => $amount, 'formatted' => Money::format($amount, $this->currency)];
    }
}
