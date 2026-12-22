<?php

namespace App\Enums;

/**
 * An order's status, stored as a string in orders.status. Allowed moves: pending → paid (App\Support\OrderPayment) and
 * pending → cancelled; paid and cancelled are final (docs/DATA_MODEL.md).
 */
enum OrderStatus: string
{
    case Pending = 'pending';
    case Paid = 'paid';
    case Cancelled = 'cancelled';
}
