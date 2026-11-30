<?php

use App\Http\Controllers\Admin\PayoutBatchController;
use App\Http\Controllers\Admin\PayoutController;
use App\Http\Controllers\Admin\SellerPerformanceController;
use App\Http\Controllers\Seller\HelpController;
use App\Http\Controllers\Seller\SellerController;
use App\Http\Controllers\Seller\SellerTermsController;
use App\Http\Controllers\Seller\SettingsController;
use Illuminate\Support\Facades\Route;

// "Shops can run a business": bank details, payout batches, onboarding, notifications, help, performance, seller terms.

Route::middleware(['auth', 'role:seller'])->prefix('seller')->name('seller.')->group(function () {
    Route::get('/settings/bank', [SettingsController::class, 'bank'])->name('settings.bank');
    Route::put('/settings/bank', [SettingsController::class, 'updateBank'])->name('settings.bank.update')->middleware('throttle:10,1,settings.bank.update');
    Route::get('/settings/notifications', [SettingsController::class, 'notifications'])->name('settings.notifications');
    Route::put('/settings/notifications', [SettingsController::class, 'updateNotifications'])->name('settings.notifications.update');
    // Settings → Telegram: the shop's notifications on Telegram (owner, the shop's group, staff: their own chat)
    Route::get('/settings/telegram', [\App\Http\Controllers\Seller\TelegramController::class, 'index'])->name('settings.telegram');
    Route::post('/settings/telegram/connect', [\App\Http\Controllers\Seller\TelegramController::class, 'connect'])->name('settings.telegram.connect')->middleware('throttle:10,1,seller.telegram.connect');
    Route::post('/settings/telegram/status', [\App\Http\Controllers\Seller\TelegramController::class, 'status'])->name('settings.telegram.status')->middleware('throttle:40,1,seller.telegram.status');
    Route::put('/settings/telegram/{link}', [\App\Http\Controllers\Seller\TelegramController::class, 'update'])->name('settings.telegram.update');
    Route::post('/settings/telegram/{link}/test', [\App\Http\Controllers\Seller\TelegramController::class, 'test'])->name('settings.telegram.test')->middleware('throttle:10,1,seller.telegram.test');
    Route::delete('/settings/telegram/{link}', [\App\Http\Controllers\Seller\TelegramController::class, 'destroy'])->name('settings.telegram.destroy');
    Route::get('/help', [HelpController::class, 'index'])->name('help');
    Route::get('/help/{guide}', [HelpController::class, 'show'])->name('help.show');
    Route::get('/performance', [SellerController::class, 'performance'])->name('performance');
    // A new version of the Seller Terms: the shop agrees before using the Seller Centre again (ShopAccess)
    Route::get('/terms', [SellerTermsController::class, 'show'])->name('terms.show');
    Route::post('/terms', [SellerTermsController::class, 'agree'])->name('terms.agree')->middleware('throttle:10,1,seller.terms.agree');
});

// Payouts and shops' bank details: admins only, with two-step sign-in like the rest of the admin area
Route::middleware(['auth', 'staff', 'staff.2fa'])->prefix('admin')->name('admin.')->group(function () {
    Route::post('/sellers/{seller}/bank/verify', [PayoutController::class, 'toggleBankVerified'])->name('sellers.bank.verify');
    Route::get('/sellers/{seller}/performance', [SellerPerformanceController::class, 'show'])->name('sellers.performance');

    // Payout batches (one bank bulk transfer for several shops)
    Route::get('/payout-batches', [PayoutBatchController::class, 'index'])->name('payout-batches.index');
    Route::get('/payout-batches/new', [PayoutBatchController::class, 'create'])->name('payout-batches.create');
    Route::post('/payout-batches', [PayoutBatchController::class, 'store'])->name('payout-batches.store');
    Route::get('/payout-batches/{batch}', [PayoutBatchController::class, 'show'])->name('payout-batches.show');
    Route::get('/payout-batches/{batch}/file', [PayoutBatchController::class, 'download'])->name('payout-batches.file');
    Route::post('/payout-batches/{batch}/paid', [PayoutBatchController::class, 'markPaid'])->name('payout-batches.paid');
    Route::post('/payout-batches/{batch}/cancel', [PayoutBatchController::class, 'cancel'])->name('payout-batches.cancel');
});

// Seller terms: the agreement every shop signs (editable under Admin → Legal pages). Not public: shops,
// the team and, while applications are open, signed-in visitors (App\Http\Middleware\SellerPoliciesAccess)
Route::view('/seller-terms', 'policies.seller-terms')->name('policies.seller_terms')->middleware(\App\Http\Middleware\SellerPoliciesAccess::class);
