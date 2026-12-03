<?php

namespace App\Models;

use App\Enums\KioskRole;
use Database\Factories\KioskFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A Shopify customer account allowed through the App Proxy, with its role:
 * a kiosk places orders, a cashier settles cash orders, a kitchen runs the board.
 * Accounts of the same branch work on the same orders. The card machine is
 * decided here, never by the browser.
 */
#[Fillable(['name', 'role', 'branch', 'shopify_customer_id', 'paymob_terminal_id', 'is_active'])]
class Kiosk extends Model
{
    /** @use HasFactory<KioskFactory> */
    use HasFactory;

    protected function casts(): array
    {
        return [
            'role' => KioskRole::class,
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

    public function hasRole(KioskRole $role): bool
    {
        return $this->role === $role;
    }
}
