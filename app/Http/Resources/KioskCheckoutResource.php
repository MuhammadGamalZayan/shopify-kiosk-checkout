<?php

namespace App\Http\Resources;

use App\Enums\PaymentMethod;
use App\Models\KioskCheckout;
use App\Support\Money;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The checkout as the kiosk page and the success page see it
 * (docs/kiosk-checkout-api.md → "Checkout object").
 *
 * @mixin KioskCheckout
 */
class KioskCheckoutResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->uuid,
            'status' => $this->status->value,
            'payment_method' => $this->payment_method->value,
            'total' => $this->money($this->total),
            'expires_at' => $this->payment_expires_at?->toIso8601ZuluString(),
            'error' => $this->error_code === null ? null : [
                'code' => $this->error_code,
                'message' => $this->error_message,
            ],
            'order' => $this->hasShopifyOrder() ? $this->order() : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function order(): array
    {
        $isCard = $this->payment_method === PaymentMethod::Card;

        return [
            'name' => $this->shopify_order_name,
            'created_at' => $this->order_created_at?->toIso8601ZuluString(),
            'payment_status' => $isCard ? 'paid' : 'pending',
            'customer_name' => $this->customer_name,
            'phone_masked' => $this->maskedPhone(),
            'branch' => $this->kiosk->branch,
            'instruction' => config('kiosk.instructions.'.$this->payment_method->value),
            'lines' => array_map(fn (array $line): array => [
                'title' => $line['title'],
                'variant_title' => $line['variant_title'],
                'quantity' => $line['quantity'],
                'options' => array_values($line['properties'] ?? []),
                'note' => $line['note'],
                'line_total' => $this->money($line['line_total']),
            ], $this->lines),
            'tax' => $this->order_tax ? $this->money($this->order_tax) : null,
            'total' => $this->money($this->total),
        ];
    }

    /**
     * @return array{amount: int, formatted: string}
     */
    private function money(int $amount): array
    {
        return ['amount' => $amount, 'formatted' => Money::format($amount, $this->currency)];
    }
}
