<?php

use App\Http\Controllers\Admin\CategoryController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Admin → Categories: departments and their sub-categories
|--------------------------------------------------------------------------
| The shop's category pages (/categories, /categories/{slug}) are in routes/web.php.
*/

Route::middleware(['auth', 'staff', 'staff.2fa'])->prefix('admin')->name('admin.')->group(function () {
    Route::get('/categories', [CategoryController::class, 'index'])->name('categories');
    Route::post('/categories', [CategoryController::class, 'store'])->name('categories.store')->middleware('throttle:30,1,admin.categories.store');
    Route::put('/categories/{category:id}', [CategoryController::class, 'update'])->name('categories.update');
    Route::delete('/categories/{category:id}', [CategoryController::class, 'destroy'])->name('categories.destroy');
});
