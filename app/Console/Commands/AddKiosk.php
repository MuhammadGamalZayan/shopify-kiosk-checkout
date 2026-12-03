<?php

namespace App\Console\Commands;

use App\Enums\KioskRole;
use App\Models\Kiosk;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Registers (or updates) the Shopify customer account a kiosk signs in with.
 * Only accounts registered here can place orders.
 */
#[Signature('kiosk:add {customer_id : Shopify customer ID of the account} {--name= : e.g. "Kiosk 1"} {--role= : kiosk (default), cashier or kitchen} {--branch= : e.g. "Downtown"} {--terminal= : Paymob card machine terminal ID (kiosks only)} {--inactive}')]
#[Description('Register a Shopify customer account as a kiosk, cashier or kitchen screen')]
class AddKiosk extends Command
{
    public function handle(): int
    {
        $customerId = (string) $this->argument('customer_id');
        if (! ctype_digit($customerId)) {
            $this->error('The customer ID must be the number from the customer page in Shopify admin.');

            return self::FAILURE;
        }

        $kiosk = Kiosk::query()->firstOrNew(['shopify_customer_id' => (int) $customerId]);

        $role = $this->option('role') !== null ? KioskRole::tryFrom((string) $this->option('role')) : ($kiosk->role ?? KioskRole::Kiosk);
        if ($role === null) {
            $this->error('The role must be kiosk, cashier or kitchen.');

            return self::FAILURE;
        }

        $kiosk->fill([
            'name' => $this->option('name') ?? $kiosk->name ?? ucfirst($role->value),
            'role' => $role,
            'branch' => $this->option('branch') ?? $kiosk->branch ?? 'Main',
            'paymob_terminal_id' => $role === KioskRole::Kiosk ? ($this->option('terminal') ?? $kiosk->paymob_terminal_id) : null,
            'is_active' => ! $this->option('inactive'),
        ])->save();

        $this->info(sprintf(
            '%s %s #%d: %s / %s, customer %s, card machine %s, %s.',
            $kiosk->wasRecentlyCreated ? 'Added' : 'Updated',
            $kiosk->role->value,
            $kiosk->id,
            $kiosk->name,
            $kiosk->branch,
            $kiosk->shopify_customer_id,
            $kiosk->paymob_terminal_id ?? 'none',
            $kiosk->is_active ? 'active' : 'inactive',
        ));

        return self::SUCCESS;
    }
}
