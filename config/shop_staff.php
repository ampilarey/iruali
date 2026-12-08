<?php

/*
|--------------------------------------------------------------------------
| Shop staff: who may open which Seller Centre pages
|--------------------------------------------------------------------------
|
| A shop owner can let people into the Seller Centre for their shop with their own sign-in
| (Seller Centre → Staff). Each staff member has one role; the route names each role may open are
| listed below, like config/staff.php does for the admin area. An entry ending in "*" matches every
| route name starting with it ("seller.orders.*" covers show, status, tracking...); any other entry
| must match exactly. A page that is on no list is closed to staff, so new Seller Centre pages stay
| owner-only until they are added here.
|
| Enforced by the role:seller middleware (App\Http\Middleware\ShopAccess) on every seller route, and
| used by the Seller Centre nav to hide links the person cannot open. The owner always sees everything.
|
*/

return [

    'access' => [

        // Everything in the Seller Centre except the owner-only pages below
        'manager' => [
            'seller.dashboard',
            'seller.products.*',
            'seller.stock', 'seller.stock.*',
            'seller.preorders', 'seller.preorders.*',
            'seller.campaigns', 'seller.campaigns.*',
            'seller.discounts', 'seller.discounts.*',
            'seller.quotes', 'seller.quotes.*',
            'seller.orders', 'seller.orders.*',
            'seller.returns',
            'seller.questions',
            'seller.reviews', 'seller.reviews.*',
            'seller.analytics',
            'seller.performance',
            'seller.profile', 'seller.profile.*', // the shop's details; the owner's own name, phone and bank details stay hidden
            'seller.settings.notifications', 'seller.settings.notifications.*',
            'seller.settings.delivery', 'seller.settings.delivery.*',
            'seller.settings.telegram', 'seller.settings.telegram.*', // their own Telegram chat for the shop's notifications
            'seller.help', 'seller.help.*',
            'seller.messages', 'seller.messages.*', // customers' item questions and the shop's thread with iruali
            'seller.terms.show', // the Seller Terms page; only the owner agrees (owner_only)
            'seller.business.*', // Business tools, except set-up, fees, closing the books, settling a trip or undoing it, and whether stock may go below zero (owner_only); and the owner's own money in and out (MoneyController)
        ],

        // Packing and handing over orders: the order pages (view, move the part along, delivery
        // details, packing slip, ready for pickup and the pickup code), the stock page and
        // product questions
        'packer' => [
            'seller.orders',
            'seller.orders.show',
            'seller.orders.status',
            'seller.orders.tracking',
            'seller.orders.packing-slip',
            'seller.orders.pickup.ready',
            'seller.orders.pickup.collected',
            'seller.stock', 'seller.stock.update',
            'seller.preorders', 'seller.preorders.arrived', // booking in stock that came; moving a promised date is for managers
            'seller.questions',
            'seller.settings.telegram', 'seller.settings.telegram.*', // their own Telegram chat: orders to pack
            'seller.help', 'seller.help.*',
            'seller.terms.show',
        ],

        // Business tools (docs/BUSINESS_TOOLS_BUILD.md, part 11). Each role opens only its own pages;
        // a feature the shop does not have stays closed whatever the role.

        // Stock, stock counts and processing
        'storekeeper' => [
            'seller.business.home',
            'seller.business.items.*', 'seller.business.units.*', 'seller.business.counts.*',
            'seller.business.batches.*',
            'seller.settings.telegram', 'seller.settings.telegram.*',
            'seller.help', 'seller.help.*',
            'seller.terms.show',
        ],

        // Purchases, paying suppliers, what the shop owes, and the suppliers themselves
        'buyer' => [
            'seller.business.home',
            'seller.business.purchases.*', 'seller.business.supplier-payments.*', 'seller.business.owe',
            'seller.business.people.index', 'seller.business.people.show', 'seller.business.people.create', 'seller.business.people.store', 'seller.business.people.statement',
            'seller.settings.telegram', 'seller.settings.telegram.*',
            'seller.help', 'seller.help.*',
            'seller.terms.show',
        ],

        // Invoices, getting paid, who owes the shop, and the customers themselves
        'sales' => [
            'seller.business.home',
            'seller.business.invoices.*', 'seller.business.customer-payments.*', 'seller.business.owed', 'seller.business.owed.*',
            'seller.business.people.index', 'seller.business.people.show', 'seller.business.people.create', 'seller.business.people.store', 'seller.business.people.statement',
            'seller.settings.telegram', 'seller.settings.telegram.*',
            'seller.help', 'seller.help.*',
            'seller.terms.show',
        ],

        // Everything in money and reports (expenses, cash and bank, wages); every other Business
        // tools page read-only (its GET pages only)
        'accountant' => [
            'seller.business.home', 'seller.business.dashboard',
            'seller.business.money.*', 'seller.business.expenses.*', 'seller.business.reports.*',
            'seller.business.workers.*',
            'seller.business.books', 'seller.business.export', 'seller.business.books.accounts.store', // adding a cash or bank account or an expense category
            'seller.business.people.index', 'seller.business.people.show', 'seller.business.people.statement',
            'seller.business.items.index', 'seller.business.items.show', 'seller.business.counts.index', 'seller.business.counts.show',
            'seller.business.purchases.index', 'seller.business.purchases.show', 'seller.business.owe',
            'seller.business.invoices.index', 'seller.business.invoices.show', 'seller.business.invoices.print', 'seller.business.owed',
            'seller.business.trips.index', 'seller.business.trips.show', 'seller.business.trips.sheet',
            'seller.business.batches.index', 'seller.business.batches.show',
            'seller.business.connections.index', 'seller.business.inbox.index',
            'seller.settings.telegram', 'seller.settings.telegram.*',
            'seller.help', 'seller.help.*',
            'seller.terms.show',
        ],
    ],

    // Never open to staff, whatever the lists above say: bank details, earnings and payouts, tax
    // registration, business verification documents, staff management and holiday mode (it closes
    // the shop to customers).
    'owner_only' => [
        'seller.earnings', 'seller.earnings.*',
        'seller.payouts', 'seller.payouts.*',
        'seller.settings.bank', 'seller.settings.bank.*',
        'seller.settings.tax', 'seller.settings.tax.*',
        'seller.settings.verification', 'seller.settings.verification.*',
        'seller.settings.holiday', 'seller.settings.holiday.*',
        'seller.staff', 'seller.staff.*',
        'seller.terms.agree', // staff see the Seller Terms page but only the owner agrees to a new version
        // Business tools: set-up (with the loss rule), its fees, closing the books and settling a trip (or undoing it) are the owner's
        'seller.business.setup', 'seller.business.setup.*',
        'seller.business.ask', 'seller.business.receipt',
        'seller.business.books.close',
        'seller.business.trips.settle',
        'seller.business.trips.unsettle',
        'seller.business.items.below-zero', // whether stock may go below zero (part 3)
    ],

    // An invitation link works for this many days
    'invitation_days' => 7,

    // Staff members plus open invitations a shop can have at once
    'max_members' => 20,

    // Invitations a shop can send per hour (sending one again counts too)
    'invitations_per_hour' => 10,

];
