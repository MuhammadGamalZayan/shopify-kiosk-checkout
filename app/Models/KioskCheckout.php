<?php

namespace App\Models;

use App\Enums\CheckoutStatus;
use App\Enums\PaymentMethod;
use App\Enums\SmsStatus;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A kiosk order attempt. Created only by the checkout service (no mass assignment):
 * prices and totals always come from Shopify, never from the request.
 *
 * lines: list of {variant_id, quantity, title, variant_title, unit_price, line_total,
 *        properties: {name: value}, note}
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
            'order_tax' => 'integer',
            'order_attempts' => 'integer',
            'sms_attempts' => 'integer',
            'payment_expires_at' => 'datetime',
            'paid_at' => 'datetime',
            'order_created_at' => 'datetime',
            'sms_sent_at' => 'datetime',
        ];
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
     * The number used for SMS: 01012345678 → 201012345678.
     */
    public function smsPhone(): string
    {
        return '20'.substr($this->customer_phone, 1);
    }

    /**
     * 010•••••678 for screens and receipts.
     */
    public function maskedPhone(): string
    {
        return substr($this->customer_phone, 0, 3).'•••••'.substr($this->customer_phone, -3);
    }
}
