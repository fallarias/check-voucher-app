<?php

use App\Http\Controllers\AccountController;
use App\Http\Controllers\PageController;
use App\Http\Controllers\VoucherLogExportController;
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

    // ── Voucher Logs: Excel export (one row per voucher) ─────────────────────
    Route::post('/voucher-logs/export', [VoucherLogExportController::class, 'prepare'])
        ->name('admin.voucher_logs.export');
    Route::get('/voucher-logs/download/{token}', [VoucherLogExportController::class, 'download'])
        ->where('token', '[A-Za-z0-9]{40}')
        ->name('admin.voucher_logs.download');
});
