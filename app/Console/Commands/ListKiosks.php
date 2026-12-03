<?php

namespace App\Console\Commands;

use App\Models\Kiosk;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('kiosk:list')]
#[Description('Show the registered kiosk, cashier and kitchen accounts')]
class ListKiosks extends Command
{
    public function handle(): int
    {
        $this->table(
            ['#', 'Name', 'Role', 'Branch', 'Shopify customer', 'Card machine (terminal)', 'Active', 'Last seen'],
            Kiosk::query()->orderBy('branch')->orderBy('id')->get()->map(fn (Kiosk $kiosk): array => [
                $kiosk->id,
                $kiosk->name,
                $kiosk->role->value,
                $kiosk->branch,
                $kiosk->shopify_customer_id,
                $kiosk->paymob_terminal_id ?? '— (cash only)',
                $kiosk->is_active ? 'yes' : 'no',
                $kiosk->last_seen_at?->diffForHumans() ?? 'never',
            ]),
        );

        return self::SUCCESS;
    }
}
