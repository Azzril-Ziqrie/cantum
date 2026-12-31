<?php

use App\Http\Controllers\Staff\PosController;
use Illuminate\Support\Facades\Route;

// Kontrak REST API POS Kasir (dipakai UI Blade maupun Rust POS client).
// Otomatis ter-load di dalam prefix `staff` + middleware `auth` dengan nama route berawalan `staff.`.
Route::prefix('api/pos')->name('pos.')->group(function () {
    Route::get('bootstrap', [PosController::class, 'bootstrap'])->middleware('throttle:60,1')->name('bootstrap');
    Route::post('quote', [PosController::class, 'quote'])->middleware('throttle:60,1')->name('quote');
    Route::post('orders', [PosController::class, 'store'])->middleware('throttle:30,1')->name('orders.store');
    Route::get('orders/{order}/receipt', [PosController::class, 'receipt'])->middleware('throttle:60,1')->name('receipt');
});
