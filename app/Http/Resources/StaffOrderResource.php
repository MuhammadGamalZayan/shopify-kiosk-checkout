<?php

namespace App\Http\Resources;

use App\Http\Resources\Concerns\PresentsPrices;
use App\Models\KioskCheckout;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * An order as the cashier and kitchen screens see it
 * (docs/kiosk-checkout-api.md → "Staff screens"). Staff see the full phone number.
 *
 * @mixin KioskCheckout
 */
class StaffOrderResource extends JsonResource
{
    use PresentsPrices;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->uuid,
            'number' => $this->shopify_order_name,
            'created_at' => ($this->order_created_at ?? $this->created_at)?->toIso8601ZuluString(),
            'kiosk' => $this->kiosk->name,
            'payment_method' => $this->payment_method->value,
            'paid' => $this->paid_at !== null || $this->cash_paid_at !== null,
            'customer' => [
                'name' => $this->customer_name,
                'phone' => $this->customer_phone,
            ],
            'lines' => array_map(fn (array $line): array => [
                'title' => $line['title'],
                'variant_title' => $line['variant_title'],
                'quantity' => $line['quantity'],
                'note' => $line['note'],
                ...$this->linePrices($line),
            ], $this->lines),
            ...$this->orderPrices(),
            'tax' => $this->order_tax ? $this->money($this->order_tax) : null,
            'kitchen_status' => $this->kitchen_status?->value,
            'kitchen_received_at' => $this->kitchen_received_at?->toIso8601ZuluString(),
            'returned_at' => $this->returned_at?->toIso8601ZuluString(),
            'closed' => $this->closedAs(),
            'closed_at' => ($this->cancelled_at ?? $this->fulfilled_at)?->toIso8601ZuluString(),
        ];
    }
}
