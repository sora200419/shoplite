<?php

return [
    // An order not paid within this many minutes is cancelled and its stock returned
    // (shoplite:cancel-expired-orders, run every minute by the scheduler).
    'order_ttl_minutes' => 15,
];
