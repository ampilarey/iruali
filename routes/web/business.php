<?php

use App\Business\Http\Controllers\BooksController;
use App\Business\Http\Controllers\BusinessHomeController;
use App\Business\Http\Controllers\PeopleController;
use App\Business\Http\Controllers\SetupController;
use Illuminate\Support\Facades\Route;

/*
| Seller Centre → Business tools (docs/BUSINESS_TOOLS_BUILD.md). Route names seller.business.*,
| under role:seller and the business middleware (business:{feature} on a feature's own pages).
| The shop's owner only for now: these routes are not in config/shop_staff.php.
*/
Route::middleware(['auth', 'role:seller', 'business'])->prefix('seller/business')->name('seller.business.')->group(function () {
    Route::get('/', [BusinessHomeController::class, 'home'])->name('home');
    Route::post('/ask/{feature}', [BusinessHomeController::class, 'ask'])->name('ask')
        ->where('feature', '[a-z_]+')->middleware('throttle:10,60,seller.business.ask');
    Route::get('/receipts/{charge}', [BusinessHomeController::class, 'receipt'])->name('receipt')->whereNumber('charge');
});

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

    Route::get('/books', [BooksController::class, 'index'])->name('books');
    Route::post('/books/accounts', [BooksController::class, 'storeAccount'])->name('books.accounts.store');
    Route::post('/books/close', [BooksController::class, 'close'])->name('books.close');
});

// A person's statement shared by its signed link (no sign-in; the link names the shop)
Route::get('/business/statements/{shop}/{party}', [PeopleController::class, 'shared'])->name('business.statement.shared')
    ->whereNumber('shop')->whereNumber('party')->middleware(['signed', 'throttle:60,1,business.statement.shared']);
