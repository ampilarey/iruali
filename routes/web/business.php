<?php

use App\Business\Http\Controllers\BusinessHomeController;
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
