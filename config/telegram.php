<?php

/*
|--------------------------------------------------------------------------
| Telegram notifications (docs/TELEGRAM_PLAN.md)
|--------------------------------------------------------------------------
|
| What a connected chat can be told. A shop's events go to its owner, its group and its staff
| (Seller Centre → Staff) whose role is listed; "owner_only" events never go to staff or a group.
| "urgent" events ring at night too; the others arrive silently during the SMS quiet hours.
|
*/

return [

    // A "Connect Telegram" link works for this many minutes
    'code_minutes' => 15,

    // The log (Admin → Telegram) keeps this many days
    'log_days' => 90,

    'shop_events' => [
        'new_order' => ['label' => 'New orders', 'hint' => 'A new order to pack, and when a transfer or cash order is paid.', 'roles' => ['manager', 'packer'], 'urgent' => true],
        'order_cancelled' => ['label' => 'Cancelled orders', 'hint' => 'An order, or your part of it, is cancelled: do not send it.', 'roles' => ['manager', 'packer'], 'urgent' => true],
        'late_order' => ['label' => 'Late orders', 'hint' => 'Paid orders waiting too long to start, or past their delivery date.', 'roles' => ['manager', 'packer']],
        'return' => ['label' => 'Returns', 'hint' => 'A customer asks to return items.', 'roles' => ['manager']],
        'dispute' => ['label' => 'Disputes', 'hint' => 'A customer opens a dispute on one of your orders.', 'roles' => ['manager']],
        'message' => ['label' => 'Messages', 'hint' => 'A customer or iruali writes to your shop.', 'roles' => ['manager']],
    ],

    'customer_events' => ['order_updates', 'delivery_updates'],
];
