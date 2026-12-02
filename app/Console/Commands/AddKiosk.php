<?php

namespace App\Console\Commands;

use App\Models\Kiosk;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Registers (or updates) the Shopify customer account a kiosk signs in with.
 * Only accounts registered here can place orders.
 */
#[Signature('kiosk:add {customer_id : Shopify customer ID of the kiosk account} {--name= : e.g. "Kiosk 1"} {--branch= : e.g. "Downtown"} {--terminal= : Paymob card machine terminal ID} {--inactive}')]
#[Description('Register a Shopify customer account as an ordering kiosk')]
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
        $kiosk->fill([
            'name' => $this->option('name') ?? $kiosk->name ?? 'Kiosk',
            'branch' => $this->option('branch') ?? $kiosk->branch ?? 'Main',
            'paymob_terminal_id' => $this->option('terminal') ?? $kiosk->paymob_terminal_id,
            'is_active' => ! $this->option('inactive'),
        ])->save();

        $this->info(sprintf(
            '%s kiosk #%d: %s / %s, customer %s, card machine %s, %s.',
            $kiosk->wasRecentlyCreated ? 'Added' : 'Updated',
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
