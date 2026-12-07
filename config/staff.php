<?php

/*
|--------------------------------------------------------------------------
| Staff roles and what each may open in /admin
|--------------------------------------------------------------------------
|
| Route names each role may open. "admin" sees everything. An entry ending in "*" matches
| every route name starting with it (e.g. "admin.orders.*" covers show, status, refund);
| any other entry must match the route name exactly (e.g. "admin.users" is the list only,
| not "admin.users.role"). Enforced by App\Http\Middleware\StaffAccess on the admin group
| and used by the admin nav to hide links the person cannot open.
|
*/

// Each role's pages (the manager's list below is these three together)
$support = [
    'admin.dashboard',
    'admin.inbox',
    'admin.my-alerts', 'admin.my-alerts.*', // their own Telegram for the alerts their role gets
    // Orders, but not money: confirming a payment or recording a refund is finance/admin.
    'admin.orders', 'admin.orders.show', 'admin.orders.status', 'admin.orders.parts.status',
    'admin.orders.bml-sync', 'admin.orders.messages.store', 'admin.orders.invoice', 'admin.orders.payment-link',
    'admin.orders.balance-due', // more time for a pre-order's balance (BookingFeeService)
    'admin.orders.parts.tracking', 'admin.orders.parts.collected', 'admin.orders.parts.packing-slip',
    // Returns: deciding them; approving, sending and recording the refund is finance's (two people)
    'admin.returns', 'admin.returns.show', 'admin.returns.approve', 'admin.returns.reject',
    'admin.reviews', 'admin.reviews.*',
    'admin.questions', 'admin.questions.*',
    'admin.newsletter', 'admin.newsletter.*',
    'admin.users', 'admin.customers.show', 'admin.customers.tags', 'admin.customers.notes',
    'admin.disputes', 'admin.disputes.*',
    'admin.complaints', 'admin.complaints.*',
    'admin.quotes', 'admin.quotes.*', // bulk quotes: follow up shops, write in a request, close it
    'admin.messages', 'admin.messages.*',
    // SMS log, test sends and resends; the switches, limit and wordings are for admins
    'admin.sms', 'admin.sms.test', 'admin.sms.export', 'admin.sms.resend', 'admin.sms.types.test',
    'admin.preorders', // late pre-orders (inbox row)
    'admin.orders.preorder-confirm', 'admin.orders.preorder-decline', // pre-orders paid once the shop confirms
];

$finance = [
    'admin.dashboard',
    'admin.inbox',
    'admin.my-alerts', 'admin.my-alerts.*', // their own Telegram for the alerts their role gets
    'admin.payouts', 'admin.payouts.*',
    'admin.sellers.commission',
    'admin.orders', 'admin.orders.show', 'admin.orders.refunded', 'admin.orders.bml-sync',
    'admin.orders.confirm-payment', 'admin.orders.payment-slip', 'admin.orders.payment-link', 'admin.orders.balance-due', // bank transfers and cash on delivery
    'admin.returns', 'admin.returns.show', 'admin.returns.refunded', 'admin.returns.refund-approve', 'admin.orders.refund-approve', // store credit is admins' only (routes/web/wallet.php)
    'admin.analytics',
    'admin.errors', 'admin.errors.show',
    'admin.audit',
    'admin.disputes', 'admin.disputes.show',
    'admin.rewards', 'admin.gift-cards', 'admin.gift-cards.*',
    'admin.customer-report', 'admin.customer-report.export', 'admin.customers.show',
    'admin.exports', 'admin.exports.*', 'admin.finance', 'admin.finance.*', 'admin.settlements', 'admin.settlements.*',
    'admin.tax', 'admin.tax.*', 'admin.orders.invoice', // GST settings, monthly GST report, shops' invoices
];

$catalogue = [
    'admin.dashboard',
    'admin.inbox',
    'admin.my-alerts', 'admin.my-alerts.*', // their own Telegram for the alerts their role gets
    'admin.brands', 'admin.brands.*',
    'admin.categories', 'admin.categories.*', // departments and their sub-categories
    'admin.products', 'admin.products.approve', 'admin.products.reject',
    'admin.product-changes', 'admin.product-changes.*',
    'admin.campaigns.*',
];

return [

    // Roles that count as staff (User::isStaff()); they must have two-step sign-in turned on.
    'roles' => ['admin', 'manager', 'support', 'finance', 'catalogue'],

    // Staff without 2FA are sent to the setup page before they can open /admin. Turn off locally.
    'require_two_factor' => (bool) env('STAFF_REQUIRE_2FA', true),

    'access' => [
        'admin' => ['admin.*'],

        // Customer support: orders, returns, moderation, users (read-only), inbox
        // Manager: oversees every shop. Everything support, finance and catalogue may open together,
        // plus the shops themselves (list, performance, approving and suspending) and the Telegram
        // log. Not for a manager: settings (site, payments, SMS, team alerts, the bot's token), staff
        // roles, legal pages, sample data, backups, and store credit (admins only). Recording a refund
        // still needs a second person (RefundApproval), whoever approved it.
        'manager' => array_values(array_unique([...$support, ...$finance, ...$catalogue,
            'admin.sellers', 'admin.sellers.performance', 'admin.sellers.approve', 'admin.sellers.reject', 'admin.sellers.suspend',
            'admin.seller-applications', 'admin.telegram',
        ])),

        'support' => $support,

        // Finance: payouts, refunds, analytics, errors (read), audit log
        'finance' => $finance,

        // Catalogue: brand pages (names, logo, banner, description, merging duplicates, authorised
        // sellers), new products waiting for approval, shops' edits to live products waiting for
        // review, and sale campaigns (brand sales show on brand pages). Not the trusted-shop switch
        // (admin.sellers.auto-approve), which is for admins.
        'catalogue' => $catalogue,
    ],

];
