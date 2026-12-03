<?php

namespace App\Enums;

enum CheckoutStatus: string
{
    /** Being priced / sent to Shopify right now. */
    case Processing = 'processing';

    /** The amount is on the card machine; waiting for the customer. */
    case AwaitingPayment = 'awaiting_payment';

    /** Card paid, Shopify order not created yet (retried automatically). */
    case Paid = 'paid';

    /** The Shopify order exists. */
    case Completed = 'completed';

    /** Card declined / machine error / Shopify refused a cash order. */
    case Failed = 'failed';

    /** Nobody paid on the card machine in time. */
    case Expired = 'expired';

    /** A cash order the cashier cancelled (cancelled in Shopify too, items restocked). */
    case Cancelled = 'cancelled';
}
