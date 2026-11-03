<?php

use App\Http\Controllers\AccountController;
use App\Http\Controllers\PageController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'admin'])->prefix('admin')->group(function () {

    // ── Employee & Admin Pages────────────────────────────────────────────────
    Route::controller(PageController::class)->group(function () {
        Route::get('/voucher/logs/page',   'admin_voucher_logs_display')    ->name('display.admin_voucher_logs');
        Route::get('/accounts/page',       'admin_manage_accounts_display') ->name('display.admin_manage_accounts');
    });

    Route::post('/accounts', [AccountController::class, 'store'])->name('admin.accounts.store');
    Route::put('/accounts/{user}/password', [AccountController::class, 'resetPassword'])->name('admin.accounts.password');
    Route::put('/accounts/{user}/status', [AccountController::class, 'updateStatus'])->name('admin.accounts.status');
});
