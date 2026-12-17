<?php

namespace App\Enums;

/** Why an order was cancelled, stored in orders.cancel_reason. */
enum CancelReason: string
{
    /** The customer cancelled their own pending order. */
    case Customer = 'customer';

    /** Still unpaid when it expired (shoplite:cancel-expired-orders). */
    case Expired = 'expired';
}
