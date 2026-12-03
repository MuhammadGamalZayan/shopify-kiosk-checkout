<?php

namespace App\Models;

use App\Enums\CheckoutStatus;
use App\Enums\KitchenStatus;
use App\Enums\PaymentMethod;
use App\Enums\SmsStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A kiosk order attempt. Created only by the checkout service (no mass assignment):
 * prices and totals always come from Shopify, never from the request.
 *
 * lines: list of {variant_id, quantity, title, variant_title, unit_price, line_total,
 *        properties: {name: value}, note, discount, discounts: [{label, code, amount}]}
 *        (line_total is before discounts; older orders have no discount keys)
 * discounts: [{label, code, amount}] for the whole order; total = subtotal - discount_total
 *
 * @property list<array<string, mixed>> $lines
 */
class KioskCheckout extends Model
{
    use HasUuids;

    protected $guarded = ['*'];

    /**
     * @return list<string>
     */
    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    protected function casts(): array
    {
        return [
            'payment_method' => PaymentMethod::class,
            'status' => CheckoutStatus::class,
            'sms_status' => SmsStatus::class,
            'lines' => 'array',
            'total' => 'integer',
            'subtotal' => 'integer',
            'discount_total' => 'integer',
            'discounts' => 'array',
            'order_tax' => 'integer',
            'order_attempts' => 'integer',
            'sms_attempts' => 'integer',
            'payment_expires_at' => 'datetime',
            'paid_at' => 'datetime',
            'order_created_at' => 'datetime',
            'sms_sent_at' => 'datetime',
            'cash_paid_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'kitchen_status' => KitchenStatus::class,
            'kitchen_received_at' => 'datetime',
            'kitchen_updated_at' => 'datetime',
            'fulfilled_at' => 'datetime',
            'returned_at' => 'datetime',
            'refunded_at' => 'datetime',
        ];
    }

    /**
     * Orders placed on the kiosks of $branch.
     *
     * @param  Builder<self>  $query
     */
    public function scopeOfBranch(Builder $query, string $branch): void
    {
        $query->whereHas('kiosk', fn (Builder $kiosks) => $kiosks->where('branch', $branch));
    }

    /**
     * Cash orders the cashier still has to take the money for: neither paid nor
     * cancelled yet.
     *
     * @param  Builder<self>  $query
     */
    public function scopeAwaitingCashier(Builder $query): void
    {
        $query->where('payment_method', PaymentMethod::Cash)
            ->where('status', CheckoutStatus::Completed)
            ->whereNotNull('shopify_order_id')
            ->whereNull('cash_paid_at')
            ->whereNull('cancelled_at');
    }

    /**
     * Orders the kitchen sent back to the cashier (cash or card), still open.
     *
     * @param  Builder<self>  $query
     */
    public function scopeReturnedToCashier(Builder $query): void
    {
        $query->whereNotNull('returned_at')
            ->whereNotNull('shopify_order_id')
            ->whereNull('kitchen_status')
            ->whereNull('cancelled_at');
    }

    /**
     * Everything on the cashier screen: cash orders to take the money for, and orders
     * the kitchen sent back.
     *
     * @param  Builder<self>  $query
     */
    public function scopeAtCashier(Builder $query): void
    {
        $query->where(function (Builder $either): void {
            $either->where(fn (Builder $awaiting) => $awaiting->awaitingCashier())
                ->orWhere(fn (Builder $returned) => $returned->returnedToCashier());
        });
    }

    public function isAwaitingCashier(): bool
    {
        return $this->payment_method === PaymentMethod::Cash
            && $this->status === CheckoutStatus::Completed
            && $this->shopify_order_id !== null
            && $this->cash_paid_at === null
            && $this->cancelled_at === null;
    }

    public function isReturnedToCashier(): bool
    {
        return $this->returned_at !== null
            && $this->shopify_order_id !== null
            && $this->kitchen_status === null
            && $this->cancelled_at === null;
    }

    /**
     * How a closed order ended, for the history: completed, cancelled or refunded.
     */
    public function closedAs(): ?string
    {
        return match (true) {
            $this->refunded_at !== null => 'refunded',
            $this->cancelled_at !== null => 'cancelled',
            $this->kitchen_status === KitchenStatus::Completed => 'completed',
            default => null,
        };
    }

    /**
     * Puts the order on the kitchen board, in the first column.
     */
    public function sendToKitchen(): void
    {
        $this->forceFill([
            'kitchen_status' => KitchenStatus::New,
            'kitchen_received_at' => now(),
            'kitchen_updated_at' => now(),
            'returned_at' => null,
        ]);
    }

    /**
     * @return BelongsTo<Kiosk, $this>
     */
    public function kiosk(): BelongsTo
    {
        return $this->belongsTo(Kiosk::class);
    }

    public function hasShopifyOrder(): bool
    {
        return $this->shopify_order_id !== null;
    }

    /**
     * The number used for SMS: 01012345678 → 1012345678, exactly what the old script
     * sent to the gateway ((int) of the typed number), which is known to deliver.
     */
    public function smsPhone(): string
    {
        return substr($this->customer_phone, 1);
    }

    /**
     * 010•••••678 for screens and receipts.
     */
    public function maskedPhone(): string
    {
        return substr($this->customer_phone, 0, 3).'•••••'.substr($this->customer_phone, -3);
    }
}
