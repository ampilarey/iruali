<?php

use App\Business\Http\Controllers\BooksController;
use App\Business\Http\Controllers\BusinessHomeController;
use App\Business\Http\Controllers\BuyingController;
use App\Business\Http\Controllers\ConnectionsController;
use App\Business\Http\Controllers\MoneyController;
use App\Business\Http\Controllers\PeopleController;
use App\Business\Http\Controllers\ProcessingController;
use App\Business\Http\Controllers\SellingController;
use App\Business\Http\Controllers\SetupController;
use App\Business\Http\Controllers\StockController;
use App\Business\Http\Controllers\TripsController;
use App\Business\Http\Controllers\WorkersController;
use Illuminate\Support\Facades\Route;

/*
| Seller Centre → Business tools (docs/BUSINESS_TOOLS_BUILD.md). Route names seller.business.*,
| under role:seller and the business middleware (business:{feature} on a feature's own pages).
| Staff open them by their role's list in config/shop_staff.php (part 11: managers everything but
| the owner_only list there; storekeeper, buyer, sales and accountant their own pages). A few owner's
| actions are checked in the controllers: the owner's own money in and out (MoneyController), going
| over a credit limit (owner or manager, SellingController), opening balances (owner or manager).
*/
Route::middleware(['auth', 'role:seller', 'business'])->prefix('seller/business')->name('seller.business.')->group(function () {
    Route::get('/', [BusinessHomeController::class, 'home'])->name('home');
    Route::post('/ask/{feature}', [BusinessHomeController::class, 'ask'])->name('ask')
        ->where('feature', '[a-z_]+')->middleware('throttle:10,60,seller.business.ask');
    Route::get('/receipts/{charge}', [BusinessHomeController::class, 'receipt'])->name('receipt')->whereNumber('charge');
});

// Seller Centre → Help → Business tools (part 13): in the person's language, like the other help pages
Route::middleware(['auth', 'role:seller'])->get('/seller/help/business', [BusinessHomeController::class, 'help'])->name('seller.help.business');

// Part 2: the set-up page, people and the books. "people" is open whenever any other feature is.
Route::middleware(['auth', 'role:seller', 'business:people'])->prefix('seller/business')->name('seller.business.')->group(function () {
    Route::get('/setup', [SetupController::class, 'show'])->name('setup');
    Route::post('/setup', [SetupController::class, 'store'])->name('setup.store');

    Route::get('/people', [PeopleController::class, 'index'])->name('people.index');
    Route::get('/people/new', [PeopleController::class, 'create'])->name('people.create');
    Route::post('/people', [PeopleController::class, 'store'])->name('people.store');
    Route::get('/people/{party}', [PeopleController::class, 'show'])->name('people.show')->whereNumber('party');
    Route::get('/people/{party}/edit', [PeopleController::class, 'edit'])->name('people.edit')->whereNumber('party');
    Route::put('/people/{party}', [PeopleController::class, 'update'])->name('people.update')->whereNumber('party');
    Route::post('/people/{party}/archive', [PeopleController::class, 'archive'])->name('people.archive')->whereNumber('party');
    Route::post('/people/{party}/opening', [PeopleController::class, 'opening'])->name('people.opening')->whereNumber('party');
    Route::post('/people/{party}/opening/{entry}/undo', [PeopleController::class, 'undoOpening'])->name('people.opening.undo')->whereNumber('party')->whereNumber('entry');
    Route::get('/people/{party}/statement', [PeopleController::class, 'statement'])->name('people.statement')->whereNumber('party');
    Route::post('/people/{party}/account-link', [PeopleController::class, 'accountLink'])->name('people.account-link')->whereNumber('party');
    Route::post('/people/{party}/account-unlink', [PeopleController::class, 'accountUnlink'])->name('people.account-unlink')->whereNumber('party');

    Route::get('/books', [BooksController::class, 'index'])->name('books');
    Route::post('/books/accounts', [BooksController::class, 'storeAccount'])->name('books.accounts.store');
    Route::post('/books/close', [BooksController::class, 'close'])->name('books.close');
    Route::get('/export', [BooksController::class, 'export'])->name('export')->middleware('throttle:6,60,seller.business.export');
});

// Part 3: stock
Route::middleware(['auth', 'role:seller', 'business:stock'])->prefix('seller/business')->name('seller.business.')->group(function () {
    Route::get('/stock', [StockController::class, 'index'])->name('items.index');
    Route::get('/stock/new', [StockController::class, 'create'])->name('items.create');
    Route::post('/stock', [StockController::class, 'store'])->name('items.store');
    Route::get('/stock/{item}', [StockController::class, 'show'])->name('items.show')->whereNumber('item');
    Route::get('/stock/{item}/edit', [StockController::class, 'edit'])->name('items.edit')->whereNumber('item');
    Route::put('/stock/{item}', [StockController::class, 'update'])->name('items.update')->whereNumber('item');
    Route::post('/stock/{item}/opening', [StockController::class, 'opening'])->name('items.opening')->whereNumber('item');
    Route::post('/stock/{item}/adjust', [StockController::class, 'adjust'])->name('items.adjust')->whereNumber('item');
    Route::post('/stock/{item}/archive', [StockController::class, 'archive'])->name('items.archive')->whereNumber('item');
    Route::post('/stock/moves/{move}/undo', [StockController::class, 'undoMove'])->name('items.undo')->whereNumber('move');
    Route::post('/stock/below-zero', [StockController::class, 'belowZero'])->name('items.below-zero');
    Route::post('/stock/units', [StockController::class, 'storeUnit'])->name('units.store');
    Route::post('/stock/{item}/listings', [StockController::class, 'link'])->name('items.listings.store')->whereNumber('item');
    Route::post('/stock/{item}/listings/{listing}/unlink', [StockController::class, 'unlink'])->name('items.listings.destroy')->whereNumber('item')->whereNumber('listing');
    Route::get('/stock-counts', [StockController::class, 'counts'])->name('counts.index');
    Route::post('/stock-counts', [StockController::class, 'startCount'])->name('counts.store');
    Route::get('/stock-counts/{count}', [StockController::class, 'showCount'])->name('counts.show')->whereNumber('count');
    Route::put('/stock-counts/{count}', [StockController::class, 'saveCount'])->name('counts.update')->whereNumber('count');
    Route::post('/stock-counts/{count}/post', [StockController::class, 'postCount'])->name('counts.post')->whereNumber('count');
    Route::post('/stock-counts/{count}/undo', [StockController::class, 'undoCount'])->name('counts.undo')->whereNumber('count');
});

// Part 4: buying
Route::middleware(['auth', 'role:seller', 'business:buying'])->prefix('seller/business')->name('seller.business.')->group(function () {
    Route::get('/purchases', [BuyingController::class, 'index'])->name('purchases.index');
    Route::get('/purchases/new', [BuyingController::class, 'create'])->name('purchases.create');
    Route::post('/purchases', [BuyingController::class, 'store'])->name('purchases.store');
    Route::get('/purchases/{doc}', [BuyingController::class, 'show'])->name('purchases.show')->whereNumber('doc');
    Route::post('/purchases/{doc}/void', [BuyingController::class, 'void'])->name('purchases.void')->whereNumber('doc');
    Route::post('/purchases/{doc}/delete-draft', [BuyingController::class, 'destroyDraft'])->name('purchases.drafts.destroy')->whereNumber('doc');
    Route::get('/pay-supplier', [BuyingController::class, 'pay'])->name('supplier-payments.create');
    Route::post('/pay-supplier', [BuyingController::class, 'storePayment'])->name('supplier-payments.store');
    Route::post('/supplier-payments/{payment}/void', [BuyingController::class, 'voidPayment'])->name('supplier-payments.void')->whereNumber('payment');
    Route::get('/what-i-owe', [BuyingController::class, 'owe'])->name('owe');
});

// Part 5: selling on invoice
Route::middleware(['auth', 'role:seller', 'business:selling'])->prefix('seller/business')->name('seller.business.')->group(function () {
    Route::get('/invoices', [SellingController::class, 'index'])->name('invoices.index');
    Route::get('/invoices/new', [SellingController::class, 'create'])->name('invoices.create');
    Route::post('/invoices', [SellingController::class, 'store'])->name('invoices.store');
    Route::get('/invoices/{doc}', [SellingController::class, 'show'])->name('invoices.show')->whereNumber('doc');
    Route::get('/invoices/{doc}/print', [SellingController::class, 'print'])->name('invoices.print')->whereNumber('doc');
    Route::post('/invoices/{doc}/void', [SellingController::class, 'void'])->name('invoices.void')->whereNumber('doc');
    Route::post('/invoices/{doc}/delete-draft', [SellingController::class, 'destroyDraft'])->name('invoices.drafts.destroy')->whereNumber('doc');
    Route::get('/get-paid', [SellingController::class, 'getPaid'])->name('customer-payments.create');
    Route::post('/get-paid', [SellingController::class, 'storePayment'])->name('customer-payments.store');
    Route::post('/customer-payments/{payment}/void', [SellingController::class, 'voidPayment'])->name('customer-payments.void')->whereNumber('payment');
    Route::get('/who-owes-me', [SellingController::class, 'owed'])->name('owed');
    Route::post('/who-owes-me/{party}/remind', [SellingController::class, 'remind'])->name('owed.remind')->whereNumber('party')
        ->middleware('throttle:20,60,seller.business.remind');
    Route::post('/who-owes-me/auto', [SellingController::class, 'autoRemind'])->name('owed.auto');
});

// Part 6: money and reports
Route::middleware(['auth', 'role:seller', 'business:money'])->prefix('seller/business')->name('seller.business.')->group(function () {
    Route::get('/dashboard', [MoneyController::class, 'dashboard'])->name('dashboard');
    Route::get('/money', [MoneyController::class, 'accounts'])->name('money.accounts');
    Route::post('/money/transfers', [MoneyController::class, 'storeTransfer'])->name('money.transfers.store');
    Route::post('/money/transfers/{transfer}/undo', [MoneyController::class, 'voidTransfer'])->name('money.transfers.void')->whereNumber('transfer');
    Route::get('/expenses', [MoneyController::class, 'expenses'])->name('expenses.index');
    Route::post('/expenses', [MoneyController::class, 'storeExpense'])->name('expenses.store');
    Route::post('/expenses/{expense}/undo', [MoneyController::class, 'voidExpense'])->name('expenses.void')->whereNumber('expense');
    Route::get('/expenses/{expense}/receipt', [MoneyController::class, 'receipt'])->name('expenses.receipt')->whereNumber('expense');
    Route::get('/reports/{report}', [MoneyController::class, 'report'])->name('reports.show')->where('report', '[a-z]+');
});

// Part 8: trips and shares (harvests, jobs: the words follow the kind of business)
Route::middleware(['auth', 'role:seller', 'business:trips'])->prefix('seller/business')->name('seller.business.')->group(function () {
    Route::get('/trips', [TripsController::class, 'index'])->name('trips.index');
    Route::post('/trips', [TripsController::class, 'store'])->name('trips.store');
    Route::post('/assets', [TripsController::class, 'storeAsset'])->name('assets.store');
    Route::get('/trips/{trip}', [TripsController::class, 'show'])->name('trips.show')->whereNumber('trip');
    Route::post('/trips/{trip}/members', [TripsController::class, 'member'])->name('trips.members')->whereNumber('trip');
    Route::post('/trips/{trip}/expenses', [TripsController::class, 'expense'])->name('trips.expenses')->whereNumber('trip');
    Route::post('/trips/{trip}/outputs', [TripsController::class, 'output'])->name('trips.outputs')->whereNumber('trip');
    // While open: a wrong line removed, a trip expense undone (whatever the money feature), its terms, or the trip voided
    Route::post('/trips/{trip}/outputs/{output}/void', [TripsController::class, 'voidOutput'])->name('trips.outputs.void')->whereNumber('trip')->whereNumber('output');
    Route::post('/trips/{trip}/expenses/{expense}/undo', [TripsController::class, 'undoExpense'])->name('trips.expenses.void')->whereNumber('trip')->whereNumber('expense');
    Route::post('/trips/{trip}/terms', [TripsController::class, 'terms'])->name('trips.terms')->whereNumber('trip');
    Route::post('/trips/{trip}/void', [TripsController::class, 'void'])->name('trips.void')->whereNumber('trip');
    Route::post('/trips/{trip}/settle', [TripsController::class, 'settle'])->name('trips.settle')->whereNumber('trip');
    Route::post('/trips/{trip}/unsettle', [TripsController::class, 'unsettle'])->name('trips.unsettle')->whereNumber('trip');
    Route::post('/trips/{trip}/pay', [TripsController::class, 'payShare'])->name('trips.pay')->whereNumber('trip');
    Route::get('/trips/{trip}/sheet', [TripsController::class, 'sheet'])->name('trips.sheet')->whereNumber('trip');
});

// Part 9: processing
Route::middleware(['auth', 'role:seller', 'business:processing'])->prefix('seller/business')->name('seller.business.')->group(function () {
    Route::get('/processing', [ProcessingController::class, 'index'])->name('batches.index');
    Route::post('/processing', [ProcessingController::class, 'store'])->name('batches.store');
    Route::get('/processing/{batch}', [ProcessingController::class, 'show'])->name('batches.show')->whereNumber('batch');
    Route::post('/processing/{batch}/undo', [ProcessingController::class, 'void'])->name('batches.void')->whereNumber('batch');
});

// Part 11: workers and pay
Route::middleware(['auth', 'role:seller', 'business:staff'])->prefix('seller/business')->name('seller.business.')->group(function () {
    Route::get('/workers', [WorkersController::class, 'index'])->name('workers.index');
    Route::get('/workers/{party}', [WorkersController::class, 'show'])->name('workers.show')->whereNumber('party');
    Route::post('/workers/{party}/entry', [WorkersController::class, 'entry'])->name('workers.entry')->whereNumber('party');
    Route::post('/workers/{party}/pay', [WorkersController::class, 'pay'])->name('workers.pay')->whereNumber('party');
    Route::post('/workers/{party}/entries/{entry}/undo', [WorkersController::class, 'undoEntry'])->name('workers.entries.undo')->whereNumber('party')->whereNumber('entry');
    Route::post('/workers/{party}/payments/{payment}/undo', [WorkersController::class, 'voidPayment'])->name('workers.payments.void')->whereNumber('party')->whereNumber('payment');
});

// Part 12: trade connections
Route::middleware(['auth', 'role:seller', 'business:connections'])->prefix('seller/business')->name('seller.business.')->group(function () {
    Route::get('/connections', [ConnectionsController::class, 'index'])->name('connections.index');
    Route::post('/connections/invite', [ConnectionsController::class, 'invite'])->name('connections.invite')->middleware('throttle:20,60,seller.business.invite');
    Route::post('/connections/{link}/end', [ConnectionsController::class, 'end'])->name('connections.end')->whereNumber('link');
    Route::get('/inbox', [ConnectionsController::class, 'inbox'])->name('inbox.index');
    Route::post('/inbox/{inbox}/confirm', [ConnectionsController::class, 'confirm'])->name('inbox.confirm')->whereNumber('inbox');
    Route::post('/inbox/{inbox}/question', [ConnectionsController::class, 'question'])->name('inbox.question')->whereNumber('inbox')->middleware('throttle:20,60,seller.business.inbox.question');
});
// Accepting an invitation: any approved shop, with or without trade connections yet (they are free and
// switched on by accepting), so not behind business:connections
Route::middleware(['auth', 'role:seller', 'business'])->prefix('seller/business')->name('seller.business.')->group(function () {
    Route::post('/connect/{code}', [ConnectionsController::class, 'accept'])->name('connections.accept')->where('code', '[A-Za-z0-9]{32}')->middleware('throttle:20,60,seller.business.connections.accept');
});
// The invitation link: opened signed in (the page says to sign in as the shop when not)
Route::get('/business/connect/{code}', [ConnectionsController::class, 'showInvite'])->name('business.connect')
    ->where('code', '[A-Za-z0-9]{32}')->middleware(['auth', 'throttle:30,1,business.connect']);

// A trip's settlement sheet by its signed link, for the crew (no sign-in)
Route::get('/business/trips/{shop}/{trip}', [TripsController::class, 'shared'])->name('business.trip.shared')
    ->whereNumber('shop')->whereNumber('trip')->middleware(['signed', 'throttle:60,1,business.trip.shared']);

// An invoice opened by its signed link (no sign-in; the link names the shop)
Route::get('/business/invoices/{shop}/{doc}', [SellingController::class, 'shared'])->name('business.invoice.shared')
    ->whereNumber('shop')->whereNumber('doc')->middleware(['signed', 'throttle:60,1,business.invoice.shared']);

// My Account → Business with shops: a person a shop linked to this account (a worker's pay, a customer's bills);
// Business records and the download for a shop that closed or is suspended
Route::middleware('auth')->group(function () {
    Route::get('/account/business', [\App\Http\Controllers\Customer\BusinessAccountController::class, 'index'])->name('account.business');
    Route::get('/account/business/export', [\App\Http\Controllers\Customer\BusinessAccountController::class, 'export'])->name('account.business.export')->middleware('throttle:6,60,account.business.export');
    // A closed (90 days) or suspended shop's own Business tools records, read-only (part 13)
    Route::get('/account/business/records', [\App\Http\Controllers\Customer\BusinessAccountController::class, 'records'])->name('account.business.records');
    Route::post('/account/business/{shop}/invoices/{doc}', [\App\Http\Controllers\Customer\BusinessAccountController::class, 'answer'])->name('account.business.answer')
        ->whereNumber('shop')->whereNumber('doc')->middleware('throttle:30,60,account.business.answer');
    Route::get('/account/business/link/{shop}/{party}', [\App\Http\Controllers\Customer\BusinessAccountController::class, 'show'])->name('business.account.link')
        ->whereNumber('shop')->whereNumber('party')->middleware(['signed', 'throttle:30,1,business.account.link']);
    Route::post('/account/business/link/{shop}/{party}', [\App\Http\Controllers\Customer\BusinessAccountController::class, 'accept'])->name('business.account.link.accept')
        ->whereNumber('shop')->whereNumber('party')->middleware(['signed', 'throttle:10,1,business.account.link.accept']);
});

// A person's statement shared by its signed link (no sign-in; the link names the shop)
Route::get('/business/statements/{shop}/{party}', [PeopleController::class, 'shared'])->name('business.statement.shared')
    ->whereNumber('shop')->whereNumber('party')->middleware(['signed', 'throttle:60,1,business.statement.shared']);
