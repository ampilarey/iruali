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
        'product' => ['label' => 'Product reviews', 'hint' => 'iruali approved or did not approve a product change.', 'roles' => ['manager']],
        'low_stock' => ['label' => 'Low stock', 'hint' => 'Once a day, the items that are running low.', 'roles' => ['manager', 'packer']],
        'quotes' => ['label' => 'Bulk quotes', 'hint' => 'A new bulk quote request, a reply, or a customer\'s answer.', 'roles' => ['manager']],
        'payout' => ['label' => 'Payouts', 'hint' => 'iruali sent a payout to your bank account.', 'roles' => [], 'owner_only' => true],
        'verification' => ['label' => 'Business verification', 'hint' => 'Your business documents were reviewed.', 'roles' => [], 'owner_only' => true],
        'business' => ['label' => 'Business tools', 'hint' => 'A Business tools fee, and a feature turning read-only when a fee is unpaid.', 'roles' => [], 'owner_only' => true],
    ],

    'customer_events' => ['order_updates', 'delivery_updates', 'wishlist'],

    /*
    | iruali's own team (Admin → My alerts): the team alerts (App\Support\TeamAlerts::EVENTS) each staff
    | role may get on their own Telegram. An admin may get every one; a manager everything about the
    | business (the three roles together, and the shop oversight alerts).
    */
    'team_events' => [
        'finance' => ['new_order', 'bank_slip', 'payment_error', 'refund_due', 'gst_due', 'booking_balance_overdue', 'bank_changed'],
        'support' => ['complaint', 'dispute_opened', 'return_requested', 'customer_message', 'message_reported', 'late_order'],
        'catalogue' => ['product_review', 'shop_application', 'item_request', 'shop_onboarded', 'ai_budget', 'campaign_join'],
        'manager' => [
            'new_order', 'bank_slip', 'payment_error', 'refund_due', 'gst_due', 'booking_balance_overdue',
            'complaint', 'dispute_opened', 'return_requested', 'customer_message', 'message_reported', 'late_order',
            'product_review', 'shop_application', 'item_request', 'shop_onboarded', 'ai_budget', 'campaign_join',
            'bank_changed', 'shop_documents',
            'shop_cancels', 'bestseller_out', 'daily_summary',
        ],
    ],

    // Team alerts that ring at night too (the rest arrive silently during the SMS quiet hours)
    'team_urgent' => ['payment_error', 'backup_failed', 'ops_problem'],

    // Shop oversight (iruali:oversight): a shop with this many paid orders cancelled in 7 days, and a
    // product with this many units sold in 30 days that is now out of stock
    'shop_cancels' => 3,
    'bestseller_units' => 5,
];
