<?php

return [
    // An order not paid within this many minutes is cancelled and its stock returned
    // (shoplite:cancel-expired-orders, run every minute by the scheduler).
    'order_ttl_minutes' => 15,

    // The SPA's address, for links in emails (the order-paid email links to /orders/{id}).
    'spa_url' => env('SPA_URL', 'http://localhost:5173'),
];
