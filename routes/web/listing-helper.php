<?php

use App\Http\Controllers\Admin\ListingHelperController;
use Illuminate\Support\Facades\Route;

// The listing helper: listings made from photos (docs/AI_LISTING_PLAN.md, docs/AI_LISTING_BUILD.md).

// Admin → Listing helper (admins only: admin.*): the switch, the Claude and Gemini keys, the service, limits
Route::middleware(['auth', 'staff', 'staff.2fa'])->prefix('admin')->name('admin.')->group(function () {
    Route::get('/listing-helper', [ListingHelperController::class, 'index'])->name('listing-helper');
    Route::put('/listing-helper/switch', [ListingHelperController::class, 'saveSwitch'])->name('listing-helper.switch');
    Route::put('/listing-helper/keys/{service}', [ListingHelperController::class, 'saveKey'])->name('listing-helper.key')
        ->whereIn('service', ['claude', 'gemini'])->middleware('throttle:10,1,admin.listing-helper.key');
    Route::post('/listing-helper/keys/{service}/test', [ListingHelperController::class, 'testKey'])->name('listing-helper.key.test')
        ->whereIn('service', ['claude', 'gemini'])->middleware('throttle:10,1,admin.listing-helper.key.test');
    Route::delete('/listing-helper/keys/{service}', [ListingHelperController::class, 'removeKey'])->name('listing-helper.key.remove')
        ->whereIn('service', ['claude', 'gemini']);
    Route::put('/listing-helper/service', [ListingHelperController::class, 'saveService'])->name('listing-helper.service');
    Route::put('/listing-helper/limits', [ListingHelperController::class, 'saveLimits'])->name('listing-helper.limits');
});
