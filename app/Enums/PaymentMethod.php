<?php

namespace App\Enums;

enum PaymentMethod: string
{
    /** Pay at the cashier: the Shopify order is created as pending. */
    case Cash = 'cash';

    /** Card machine (Paymob POS): the Shopify order is created once paid. */
    case Card = 'card';
}
