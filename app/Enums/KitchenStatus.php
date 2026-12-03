<?php

namespace App\Enums;

/**
 * The columns of the kitchen board. An order enters at New once it is paid (card:
 * when the Shopify order is created; cash: when the cashier presses Paid).
 * Completed is final and fulfils the order in Shopify.
 */
enum KitchenStatus: string
{
    case New = 'new';
    case InProgress = 'in_progress';
    case Ready = 'ready';
    case Completed = 'completed';

    public function isFinal(): bool
    {
        return $this === self::Completed;
    }
}
