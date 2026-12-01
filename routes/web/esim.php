<?php

use App\Http\Controllers\Admin\EsimController;
use App\Http\Controllers\Customer\EsimController as CustomerEsimController;
use Illuminate\Support\Facades\Route;

// Travel eSIMs through eSIM Access (docs/ESIM_PLAN.md).

// Admin → eSIM (admins only: admin.*): the connection, pricing, featured destinations and the plans
Route::middleware(['auth', 'staff', 'staff.2fa'])->prefix('admin')->name('admin.')->group(function () {
    Route::get('/esim', [EsimController::class, 'index'])->name('esim');
    Route::put('/esim/keys', [EsimController::class, 'saveKeys'])->name('esim.keys')->middleware('throttle:10,1,admin.esim.keys');
    Route::delete('/esim/keys', [EsimController::class, 'removeKeys'])->name('esim.keys.remove');
    Route::put('/esim/settings', [EsimController::class, 'saveSettings'])->name('esim.settings');
    Route::post('/esim/sync', [EsimController::class, 'sync'])->name('esim.sync')->middleware('throttle:6,1,admin.esim.sync');
    Route::put('/esim/packages/{package}', [EsimController::class, 'togglePackage'])->name('esim.packages.toggle');
});

// /esim: destinations, a destination's plans, buying one (signed in or as a guest), and the order
// page's "is my eSIM ready?" check
Route::get('/esim', [CustomerEsimController::class, 'index'])->name('esim');
Route::post('/esim/status/{order}/{token?}', [CustomerEsimController::class, 'status'])->name('esim.status')->middleware('throttle:40,1,esim.status');
Route::get('/esim/{code}', [CustomerEsimController::class, 'show'])->name('esim.show')->where('code', '[A-Za-z0-9!-]{2,30}');
Route::post('/esim/{code}/buy', [CustomerEsimController::class, 'buy'])->name('esim.buy')->where('code', '[A-Za-z0-9!-]{2,30}')->middleware('throttle:10,1,esim.buy');
