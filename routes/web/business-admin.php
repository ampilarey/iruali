<?php

use App\Business\Http\Controllers\Admin\BusinessAdminController;
use Illuminate\Support\Facades\Route;

/*
| Admin → Business tools (docs/BUSINESS_TOOLS_BUILD.md): which features each shop has, their prices,
| and the charges. Admins only (admin.* in config/staff.php).
*/
Route::middleware(['auth', 'staff', 'staff.2fa'])->prefix('admin/business')->name('admin.business.')->group(function () {
    Route::get('/', [BusinessAdminController::class, 'index'])->name('index');
    Route::get('/shops/{seller}', [BusinessAdminController::class, 'shop'])->name('shop')->whereNumber('seller');
    Route::put('/shops/{seller}', [BusinessAdminController::class, 'save'])->name('save')->whereNumber('seller');
    Route::get('/shops/{seller}/support', [BusinessAdminController::class, 'support'])->name('support')->whereNumber('seller');
    Route::post('/charges/{charge}/transfer', [BusinessAdminController::class, 'transfer'])->name('charges.transfer')->whereNumber('charge');
    Route::post('/charges/{charge}/waive', [BusinessAdminController::class, 'waive'])->name('charges.waive')->whereNumber('charge');
    Route::post('/charges/{charge}/void', [BusinessAdminController::class, 'void'])->name('charges.void')->whereNumber('charge');
    Route::get('/charges/{charge}/receipt', [BusinessAdminController::class, 'receipt'])->name('charges.receipt')->whereNumber('charge');
});
