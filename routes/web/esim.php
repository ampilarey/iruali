<?php

use App\Http\Controllers\Admin\EsimController;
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
