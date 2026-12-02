<?php

namespace App\Models;

use Database\Factories\KioskFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A Shopify customer account that is allowed to place kiosk orders.
 * The card machine is decided here, never by the browser.
 */
#[Fillable(['name', 'branch', 'shopify_customer_id', 'paymob_terminal_id', 'is_active'])]
class Kiosk extends Model
{
    /** @use HasFactory<KioskFactory> */
    use HasFactory;

    protected function casts(): array
    {
        return [
            'shopify_customer_id' => 'integer',
            'is_active' => 'boolean',
            'last_seen_at' => 'datetime',
        ];
    }

    /**
     * @param  Builder<self>  $query
     */
    public function scopeActive(Builder $query): void
    {
        $query->where('is_active', true);
    }
}
