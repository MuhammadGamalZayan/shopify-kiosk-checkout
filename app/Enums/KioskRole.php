<?php

namespace App\Enums;

/**
 * What a signed-in Shopify customer account is allowed to do.
 */
enum KioskRole: string
{
    /** Self-ordering screen: places orders. */
    case Kiosk = 'kiosk';

    /** Cashier screen: marks cash orders as paid or cancels them. */
    case Cashier = 'cashier';

    /** Kitchen screen: moves paid orders across the board. */
    case Kitchen = 'kitchen';
}
