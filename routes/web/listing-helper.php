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
    // Section 6: other shops and the fee; a shop allowed or not (from the shop's admin page)
    Route::put('/listing-helper/shops', [ListingHelperController::class, 'saveShops'])->name('listing-helper.shops');
    Route::post('/listing-helper/shops/{seller}', [ListingHelperController::class, 'allowShop'])->name('listing-helper.shop')->whereNumber('seller');
    // One shop's own fee and limits (empty follows the common setting)
    Route::put('/listing-helper/shops/{seller}/settings', [ListingHelperController::class, 'saveShopSettings'])->name('listing-helper.shop.settings')->whereNumber('seller');
    // What the helper read and found for a product, for the admin who approves it
    Route::get('/listing-helper/products/{product}', [ListingHelperController::class, 'product'])->name('listing-helper.product');
    Route::get('/listing-helper/drafts/{listing}/photos/{n}', [ListingHelperController::class, 'photo'])->name('listing-helper.photo')->whereNumber('n');
});

// Seller Centre → Products → Add from photos (a 404 for a shop that may not use the helper)
Route::middleware(['auth', 'role:seller'])->prefix('seller')->name('seller.')->group(function () {
    Route::get('/products/from-photos', [\App\Http\Controllers\Seller\ListingHelperController::class, 'create'])->name('products.from-photos');
    // The same helper from the address of the product's page, on a page of its own
    Route::get('/products/from-page', [\App\Http\Controllers\Seller\ListingHelperController::class, 'createFromPage'])->name('products.from-page');
    // The product form's "Translate to Dhivehi" button: fills the Dhivehi boxes from the English ones, saves nothing
    Route::post('/products/translate-dhivehi', [\App\Http\Controllers\Seller\ListingHelperController::class, 'translate'])->name('products.translate-dhivehi')->middleware('throttle:20,60,seller.products.translate-dhivehi');
    Route::post('/products/from-photos', [\App\Http\Controllers\Seller\ListingHelperController::class, 'store'])->name('products.from-photos.store')->middleware('throttle:20,60,seller.products.from-photos');
    Route::get('/products/from-photos/{listing}', [\App\Http\Controllers\Seller\ListingHelperController::class, 'show'])->name('products.from-photos.show');
    Route::get('/products/from-photos/{listing}/status', [\App\Http\Controllers\Seller\ListingHelperController::class, 'status'])->name('products.from-photos.status')->middleware('throttle:60,1,seller.products.from-photos.status');
    Route::get('/products/from-photos/{listing}/photos/{n}', [\App\Http\Controllers\Seller\ListingHelperController::class, 'photo'])->name('products.from-photos.photo')->whereNumber('n');
    Route::delete('/products/from-photos/{listing}', [\App\Http\Controllers\Seller\ListingHelperController::class, 'discard'])->name('products.from-photos.discard');
    Route::post('/products/from-photos/ask', [\App\Http\Controllers\Seller\ListingHelperController::class, 'ask'])->name('products.from-photos.ask')->middleware('throttle:5,60,seller.products.from-photos.ask');
});
